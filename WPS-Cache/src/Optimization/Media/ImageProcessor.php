<?php

declare(strict_types=1);

namespace WPSCache\Optimization\Media;

use Imagick;
use Throwable;
use WPSCache\Config\Settings;

/** Local Imagick/GD image pipeline. External/cloud processors can use its filters. */
final class ImageProcessor
{
    private const STATS_OPTION = 'wpsc_image_stats';
    private const BACKUP_HEADER = "<?php exit; __halt_compiler(); ?>\n";

    public function __construct(private readonly Settings $settings)
    {
    }

    private const FORMATS = ['jpg' => 'jpeg', 'jpeg' => 'jpeg', 'png' => 'png', 'webp' => 'webp', 'avif' => 'avif', 'gif' => 'gif', 'pdf' => 'pdf'];
    private const VARIANTS = ['webp' => 'image_generate_webp', 'avif' => 'image_generate_avif', 'lqip' => 'media_lqip'];

    /** @return array{success: bool, saved: int, variants: list<string>, message: string} */
    public function optimizeFile(string $file, int $attachmentId = 0, bool $backup = true): array
    {
        $error = ['success' => false, 'saved' => 0, 'variants' => []];
        $format = self::FORMATS[strtolower(pathinfo($file, PATHINFO_EXTENSION))] ?? '';
        if ($format === '' || !$this->allowed($file) || !is_file($file) || !@filesize($file)) {
            return $error + ['message' => 'File is missing, excluded or unsupported.'];
        }
        $preserve = $this->settings->enabled('image_preserve_original_file');
        $requested = [];
        if ($format === 'jpeg' || $format === 'png') {
            foreach (self::VARIANTS as $type => $setting) {
                if ($this->settings->enabled($setting)) {
                    $requested[$type] = $file . ImageVariants::SUFFIXES[$type];
                }
            }
        }
        if ($preserve && !$requested) {
            return $error + ['message' => 'Select a delivery format for this JPEG or PNG.'];
        }
        $lock = $this->openState($file, $state);
        if (!$lock) {
            return $error + ['message' => 'Image state is unavailable or another worker is processing this file.'];
        }
        try {
            $before = $this->fingerprint($file);
            $same = $before['hash'] === ($state['source']['hash'] ?? '');
            $refresh = $same && $before !== $state['source'];
            $replace = !$preserve && (!$same || empty($state['processed']));
            $quality = max(1, min(100, $this->settings->integer('image_quality')));
            $pending = [];
            $variants = [];
            foreach ($requested as $type => $path) {
                $entry = $state['variants'][$type] ?? null;
                if (is_link($path) || (file_exists($path) && !$this->owned($path, $entry))) {
                    if ($entry !== null) {
                        unset($state['variants'][$type]);
                        $refresh = true;
                    }
                    continue;
                }
                if (!$replace && $same && is_file($path) && ($entry['quality'] ?? null) === $quality) {
                    if (filemtime($path) !== ($entry['mtime'] ?? null)) {
                        $state['variants'][$type]['mtime'] = filemtime($path);
                        $refresh = true;
                    }
                    $variants[] = $path;
                } else {
                    $pending[$type] = $path;
                }
            }
            if (!$replace && !$pending) {
                if ($refresh) {
                    $state['source'] = $before;
                    if (!$this->writeState($lock, $state)) {
                        return $error + ['message' => 'Could not refresh processing metadata.'];
                    }
                }
                $ok = !$preserve || $variants !== [];
                return ['success' => $ok, 'saved' => 0, 'variants' => $variants,
                    'message' => $ok ? 'Already processed. Restore the original to recompress.' : 'No writable variant targets.'];
            }
            if ($replace && $backup && $this->settings->enabled('image_backup_originals')) {
                if (!$this->backup($file, $state) || !$this->writeState($lock, $state)) {
                    return $error + ['message' => 'Could not verify the protected original.'];
                }
            }

            $result = $replace ? apply_filters('wpsc_optimize_image_file', null, $file, $this->settings, $attachmentId) : null;
            if ($replace && !is_array($result)) {
                if ($format === 'pdf' || ($format === 'jpeg' && $this->settings->enabled('image_lossless'))) {
                    $result = $this->optimizeExternal($file, $format);
                }
            }
            if (is_array($result) && empty($result['success'])) {
                return $error + ['message' => (string) ($result['message'] ?? 'Optimization failed.')];
            }

            $encodeOriginal = $replace && !is_array($result);
            $written = [];
            if ($encodeOriginal || $pending) {
                $written = $this->encodeImage($file, $format, $encodeOriginal, $pending, $quality);
            }
            if ($encodeOriginal && !isset($written['source'])) {
                return $error + ['message' => 'No compatible encoder or safe memory budget for this image.'];
            }
            unset($written['source']);
            $after = $replace ? $this->fingerprint($file) : $before;
            if (!$same || $before['hash'] !== $after['hash']) {
                // Invalidate stale copies even when a format was disabled since the previous run.
                $this->removeVariants($file, $state, $written);
            }
            foreach ($written as $type => $path) {
                $state['variants'][$type] = $this->fingerprint($path) + ['quality' => $quality];
                $variants[] = $path;
            }
            $state['source'] = $after;
            $state['processed'] = $replace || ($same && !empty($state['processed']));
            if (!$this->writeState($lock, $state)) {
                return $error + ['message' => 'Could not save processing metadata.'];
            }
            if ($preserve && !$variants) {
                return $error + ['message' => 'No delivery variants could be generated.'];
            }
            $saved = max(0, $before['size'] - $after['size']);
        } catch (Throwable) {
            return $error + ['message' => 'The image could not be processed safely.'];
        } finally {
            fclose($lock);
        }
        if ($replace || $written !== []) {
            $this->recordStats($saved, count($written));
            do_action('wpsc_image_optimized', $file, $saved, $variants, $attachmentId);
        }
        return ['success' => true, 'saved' => $saved, 'variants' => $variants,
            'message' => (string) ($result['message'] ?? ($replace ? 'Processed locally.' : 'Source preserved.'))];
    }

    /** @return resource|false */
    private function openState(string $file, ?array &$state, bool $create = true)
    {
        $path = $file . ImageVariants::STATE;
        if (is_link($path)) {
            return false;
        }
        $exists = is_file($path);
        if (!$exists && !$create) {
            return false;
        }
        $handle = @fopen($path, $exists ? 'r+b' : 'x+b');
        if (!$handle) {
            return false;
        }
        if (@flock($handle, LOCK_EX | LOCK_NB)) {
            if (!$exists) {
                @chmod($path, 0600);
                $state = ['wpsc' => 1, 'variants' => []];
                if ($this->writeState($handle, $state)) {
                    return $handle;
                }
            } else {
                $data = json_decode((string) fread($handle, 4096), true, 6);
                if (($data['wpsc'] ?? null) === 1 && is_array($data['variants'] ?? null)) {
                    $state = $data;
                    return $handle;
                }
            }
        }
        fclose($handle);
        return false;
    }

    /** @param resource $handle */
    private function writeState($handle, array $state): bool
    {
        $json = json_encode($state, JSON_THROW_ON_ERROR);
        return strlen($json) < 4096 && rewind($handle) && @fwrite($handle, $json) === strlen($json)
            && @ftruncate($handle, strlen($json)) && fflush($handle);
    }

    /** @return array{hash:string,size:int,mtime:int} */
    private function fingerprint(string $file): array
    {
        clearstatcache(true, $file);
        $hash = @hash_file('sha256', $file);
        $size = @filesize($file);
        $mtime = @filemtime($file);
        if (!$hash || !$size || !$mtime) {
            throw new \RuntimeException('Could not inspect image.');
        }
        return ['hash' => $hash, 'size' => $size, 'mtime' => $mtime];
    }

    private function owned(string $path, mixed $entry): bool
    {
        return is_array($entry) && is_file($path) && !is_link($path) && @filesize($path) === ($entry['size'] ?? null)
            && is_string($entry['hash'] ?? null) && @hash_file('sha256', $path) === $entry['hash'];
    }

    private function removeVariants(string $file, array &$state, array $keep = []): void
    {
        foreach (ImageVariants::SUFFIXES as $type => $suffix) {
            if (!isset($keep[$type]) && $this->owned($file . $suffix, $state['variants'][$type] ?? null)) {
                @unlink($file . $suffix);
            }
        }
        $state['variants'] = [];
    }

    public function deleteGeneratedFiles(string $file): void
    {
        if (!$this->allowed($file, true) || !($lock = $this->openState($file, $state, false))) {
            return;
        }
        try {
            $this->removeVariants($file, $state);
            $backup = $this->backupPath($file);
            if ($this->owned($backup, $state['backup'] ?? null)) {
                @unlink($backup);
            }
        } finally {
            fclose($lock);
        }
        @unlink($file . ImageVariants::STATE);
    }

    public function restore(string $file): bool
    {
        $backup = $this->backupPath($file);
        if (!$this->allowed($file) || !$this->validBackup($backup) || !($lock = $this->openState($file, $state))) {
            return false;
        }
        $temporary = $file . '.wpsc-restore-' . bin2hex(random_bytes(8));
        try {
            // Pre-manifest backups have the same guarded header but no recorded hash.
            if (isset($state['backup']) && !$this->owned($backup, $state['backup'])) {
                return false;
            }
            if (!$this->transfer($backup, $temporary, true) || !@rename($temporary, $file)) {
                return false;
            }
            $this->removeVariants($file, $state);
            unset($state['source'], $state['processed']);
            $state['backup'] ??= $this->fingerprint($backup);
            if (!$this->writeState($lock, $state)) {
                return false;
            }
        } catch (Throwable) {
            return false;
        } finally {
            fclose($lock);
            if (is_file($temporary)) {
                @unlink($temporary);
            }
        }
        do_action('wpsc_image_restored', $file);
        return true;
    }

    private function backupPath(string $file): string
    {
        return $file . '.wps-original.php';
    }

    private function validBackup(string $backup): bool
    {
        return is_file($backup) && !is_link($backup) && @filesize($backup) > strlen(self::BACKUP_HEADER)
            && @file_get_contents($backup, false, null, 0, strlen(self::BACKUP_HEADER)) === self::BACKUP_HEADER;
    }

    private function backup(string $file, array &$state): bool
    {
        $backup = $this->backupPath($file);
        if (is_link($backup)) {
            return false;
        }
        if (isset($state['backup'])) {
            return $this->owned($backup, $state['backup']) && $this->validBackup($backup);
        }
        if (!is_file($backup)) {
            $temporary = $backup . '.tmp-' . bin2hex(random_bytes(8)) . '.php';
            if (!$this->transfer($file, $temporary, false) || !@rename($temporary, $backup)) {
                @unlink($temporary);
                return false;
            }
        }
        if (!$this->validBackup($backup)) {
            return false;
        }
        $state['backup'] = $this->fingerprint($backup);
        return true;
    }

    private function transfer(string $source, string $temporary, bool $restore): bool
    {
        $input = @fopen($source, 'rb');
        if (!$input) {
            return false;
        }
        $output = @fopen($temporary, 'xb');
        if (!$output) {
            fclose($input);
            return false;
        }
        try {
            @chmod($temporary, $restore ? 0644 : 0600);
            $length = strlen(self::BACKUP_HEADER);
            $expected = (int) filesize($source) - ($restore ? $length : 0);
            $header = $restore ? fread($input, $length) === self::BACKUP_HEADER : @fwrite($output, self::BACKUP_HEADER) === $length;
            return $header && $expected > 0 && @stream_copy_to_stream($input, $output) === $expected && fflush($output);
        } finally {
            fclose($input);
            fclose($output);
        }
    }

    /** @return array<string, bool> */
    public function capabilities(array $capabilities = []): array
    {
        $imagick = $this->imagickAvailable();
        try {
            $formats = $imagick ? array_map('strtoupper', Imagick::queryFormats()) : [];
        } catch (Throwable) {
            $formats = [];
        }
        return $capabilities + [
            'imagick' => $imagick,
            'gd' => extension_loaded('gd'),
            'webp' => in_array('WEBP', $formats, true) || function_exists('imagewebp'),
            'avif' => in_array('AVIF', $formats, true) || function_exists('imageavif'),
            'animated_gif' => in_array('GIF', $formats, true),
            'exif' => extension_loaded('exif'),
            'pdf' => $this->binary('pdf') !== null,
            'lossless_jpeg' => $this->binary('jpeg') !== null,
        ];
    }

    private function binary(string $format): ?string
    {
        $name = $format === 'pdf' ? 'WPSC_GHOSTSCRIPT_BINARY' : 'WPSC_JPEGTRAN_BINARY';
        if (!defined($name) || !function_exists('proc_open') || !function_exists('proc_get_status') || !function_exists('proc_terminate')) {
            return null;
        }
        $path = realpath((string) constant($name));
        $names = $format === 'pdf' ? ['gs', 'gs.exe', 'gswin32c.exe', 'gswin64c.exe'] : ['jpegtran', 'jpegtran.exe'];
        return $path && is_file($path) && is_executable($path) && in_array(strtolower(basename($path)), $names, true) ? $path : null;
    }

    /** @return array{success:bool,message:string} */
    private function optimizeExternal(string $file, string $format): array
    {
        $binary = $this->binary($format);
        $tool = $format === 'pdf' ? 'Ghostscript' : 'jpegtran';
        if (!$binary) {
            return ['success' => false, 'message' => 'A trusted ' . $tool . ' executable is required.'];
        }
        $temporary = $this->temporary($file, $format);
        try {
            if ($format === 'pdf') {
                if (@file_get_contents($file, false, null, 0, 5) !== '%PDF-' || str_contains($temporary, '%')) {
                    return ['success' => false, 'message' => 'Unsupported PDF file.'];
                }
                $command = [$binary, '-sDEVICE=pdfwrite', '-dCompatibilityLevel=1.6', '-dPDFSETTINGS=/ebook',
                    '-dNOPAUSE', '-dQUIET', '-dBATCH', '-dSAFER', '-sOutputFile=' . $temporary, '-f', realpath($file)];
            } else {
                // Stripping the orientation tag alone turns portrait photographs sideways.
                $copy = $this->settings->enabled('image_preserve_exif') || $this->orientation($file) !== 1 ? 'all' : 'none';
                $command = [$binary, '-copy', $copy, '-optimize', '-progressive', '-outfile', $temporary, realpath($file)];
            }
            $success = $this->run($command) && $this->publish($temporary, $file, $format, true);
            return ['success' => $success, 'message' => $success ? 'Processed with ' . $tool . '.' : $tool . ' could not produce a valid output.'];
        } finally {
            @unlink($temporary);
        }
    }

    private function run(array $command): bool
    {
        // Direct descriptors avoid deadlocks on a full stdout/stderr pipe.
        $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
        $child = @proc_open($command, [['file', $null, 'r'], ['file', $null, 'w'], ['file', $null, 'w']], $pipes, null, null, ['bypass_shell' => true]);
        if (!is_resource($child)) {
            return false;
        }
        try {
            $end = hrtime(true) + 20_000_000_000;
            do {
                $status = proc_get_status($child);
                if (!$status['running']) {
                    return $status['exitcode'] === 0;
                }
                usleep(30000);
            } while (hrtime(true) < $end);
            proc_terminate($child, 9);
            return false;
        } finally {
            proc_close($child);
        }
    }

    private function temporary(string $file, string $format): string
    {
        return dirname($file) . DIRECTORY_SEPARATOR . '.wpsc-' . bin2hex(random_bytes(10)) . '.' . $format;
    }

    private function publish(string $temporary, string $target, string $format, bool $smallerOnly): bool
    {
        clearstatcache(true, $temporary);
        if (!is_file($temporary) || is_link($temporary) || is_link($target) || ($size = (int) @filesize($temporary)) < 12) {
            return false;
        }
        if ($format === 'pdf') {
            if (@file_get_contents($temporary, false, null, 0, 5) !== '%PDF-'
                || !str_contains((string) @file_get_contents($temporary, false, null, -min($size, 1024)), '%%EOF')) {
                return false;
            }
        } elseif (!($info = @getimagesize($temporary)) || $info['mime'] !== 'image/' . $format) {
            return false;
        } elseif (($format === 'jpeg' && @file_get_contents($temporary, false, null, -2) !== "\xFF\xD9")
            || ($format === 'png' && @file_get_contents($temporary, false, null, -8, 4) !== 'IEND')
            || ($format === 'webp' && unpack('V', (string) @file_get_contents($temporary, false, null, 4, 4))[1] !== $size - 8)) {
            return false;
        }
        if ($smallerOnly && $size >= (int) filesize($target)) {
            return true;
        }
        @chmod($temporary, is_file($target) ? ((int) fileperms($target) & 0666) : 0644);
        return @rename($temporary, $target);
    }

    private function withinBudget(int $width, int $height, int $frames = 1): bool
    {
        $pixels = $width * $height * $frames;
        $limit = ini_parse_quantity((string) ini_get('memory_limit'));
        $available = $limit > 0 ? $limit - memory_get_usage(true) - 8 * 1024 * 1024 : PHP_INT_MAX;
        return $pixels > 0 && $pixels <= 32_000_000 && $pixels * ($this->imagickAvailable() ? 32 : 14) <= $available;
    }

    /** Avoid silently flattening animated PNG, WebP and AVIF sources. */
    private function animated(string $file, string $format): bool
    {
        if ($format === 'webp' || $format === 'avif') {
            $head = (string) @file_get_contents($file, false, null, 0, 64);
            return $format === 'webp'
                ? substr($head, 12, 4) === 'VP8X' && (ord($head[20] ?? "\0") & 2) !== 0
                : str_contains($head, 'avis');
        }
        if ($format !== 'png') {
            return false;
        }
        $stream = @fopen($file, 'rb');
        if (!$stream) {
            return true;
        }
        try {
            fseek($stream, 8);
            for ($i = 0; $i < 256; ++$i) {
                $chunk = fread($stream, 8);
                if (strlen($chunk) !== 8 || substr($chunk, 4) === 'acTL') {
                    return true;
                }
                if (substr($chunk, 4) === 'IDAT') {
                    return false;
                }
                if (fseek($stream, unpack('N', $chunk)[1] + 4, SEEK_CUR) !== 0) {
                    break;
                }
            }
            return true;
        } finally {
            fclose($stream);
        }
    }

    /** @return array<string, string> Successful writes, including an unchanged smaller source. */
    private function encodeImage(string $file, string $format, bool $replace, array $pending, int $quality): array
    {
        $info = @getimagesize($file);
        if (!$info || $info['mime'] !== 'image/' . $format || !$this->withinBudget($info[0], $info[1])
            || $this->animated($file, $format)) {
            return [];
        }
        $changed = false;
        if ($this->imagickAvailable()) {
            if ($format === 'gif') {
                $probe = new Imagick();
                $probe->pingImage($file);
                $frames = $probe->getNumberImages();
                $probe->clear();
                if ($frames > 256 || !$this->withinBudget($info[0], $info[1], $frames)) {
                    return [];
                }
            }
            $source = new Imagick($file);
            if ($source->getNumberImages() > 1) {
                if ($format !== 'gif') {
                    return [];
                }
                $source = $source->coalesceImages();
                foreach ($source as $frame) {
                    $this->configureImagick($frame);
                }
                $source = $source->deconstructImages();
            } else {
                $source->autoOrient();
                if ($replace) {
                    $this->resizeImagick($source);
                    $this->configureImagick($source);
                    $changed = $this->settings->integer('image_watermark_id') > 0;
                } elseif (!$this->settings->enabled('image_preserve_exif')) {
                    $source->stripImage();
                }
                $changed = $changed || $source->getImageWidth() !== $info[0] || $source->getImageHeight() !== $info[1];
            }
        } else {
            if (!extension_loaded('gd') || $format === 'gif' || !function_exists('imagecreatefrom' . $format)) {
                return [];
            }
            $decoder = 'imagecreatefrom' . $format;
            $source = @$decoder($file);
            if (!$source instanceof \GdImage) {
                return [];
            }
            if ($format === 'jpeg') {
                $orientation = $this->orientation($file);
                if ($orientation === 0 || ($replace && $this->settings->enabled('image_preserve_exif') && $this->hasExif($file))) {
                    return [];
                }
                $source = $this->orientGd($source, $orientation);
                $changed = $orientation !== 1;
            } else {
                if (!imageistruecolor($source)) {
                    imagepalettetotruecolor($source);
                }
                imagealphablending($source, false);
                imagesavealpha($source, true);
            }
            if ($replace) {
                $source = $this->resizeGd($source, $format);
                $changed = $changed || imagesx($source) !== $info[0] || imagesy($source) !== $info[1];
            }
        }

        // All outputs share one decode. Never transcode a freshly compressed JPEG for its siblings.
        $outputs = $replace ? ['source' => $file] + $pending : $pending;
        $written = [];
        foreach ($outputs as $type => $target) {
            $codec = match ($type) {
                'source' => $format,
                'lqip' => 'jpeg',
                default => $type,
            };
            $temporary = $this->temporary($target, $codec);
            try {
                $encoded = $source instanceof Imagick
                    ? $this->writeImagick($source, $temporary, $type, $codec, $quality)
                    : $this->writeGd($source, $temporary, $type, $codec, $quality);
                if ($encoded && $this->publish($temporary, $target, $codec, $type === 'source' && !$changed)) {
                    $written[$type] = $target;
                } elseif ($type === 'source') {
                    break;
                }
            } catch (Throwable) {
                if ($type === 'source') {
                    break;
                }
            } finally {
                @unlink($temporary);
            }
        }
        return $written;
    }

    private function writeImagick(Imagick $source, string $path, string $type, string $codec, int $quality): bool
    {
        if ($type === 'source') {
            return $source->getNumberImages() > 1 ? $source->writeImages($path, true) : $source->writeImage($path);
        }
        $image = clone $source;
        if ($type === 'lqip') {
            $image->thumbnailImage(32, 32, true);
            $image->stripImage();
            $quality = 25;
        }
        $image->setImageFormat($codec);
        $image->setImageCompressionQuality($quality);
        return $image->writeImage($path);
    }

    private function writeGd(\GdImage $source, string $path, string $type, string $codec, int $quality): bool
    {
        if ($type === 'lqip') {
            $width = imagesx($source);
            $height = imagesy($source);
            $ratio = min(1.0, 32 / max($width, $height));
            $preview = imagecreatetruecolor(max(1, (int) round($width * $ratio)), max(1, (int) round($height * $ratio)));
            imagefill($preview, 0, 0, imagecolorallocate($preview, 255, 255, 255));
            return imagecopyresampled($preview, $source, 0, 0, 0, 0, imagesx($preview), imagesy($preview), $width, $height)
                && @imagejpeg($preview, $path, 25);
        }
        if ($type === 'source') {
            $quality = $this->settings->enabled('image_lossless') ? 100 : $this->smartQuality(imagesx($source), imagesy($source));
        }
        return match ($codec) {
            'jpeg' => @imagejpeg($source, $path, $quality),
            'png' => @imagepng($source, $path, $this->settings->enabled('image_lossless') ? 9 : 7),
            'webp' => function_exists('imagewebp') && @imagewebp($source, $path, $quality),
            'avif' => function_exists('imageavif') && @imageavif($source, $path, $quality),
            default => false,
        };
    }

    private function hasExif(string $file): bool
    {
        return str_contains((string) @file_get_contents($file, false, null, 0, 65536), "Exif\0\0");
    }

    /** Zero means there may be an orientation tag but no safe reader. */
    private function orientation(string $file): int
    {
        if (!$this->hasExif($file)) {
            return 1;
        }
        if (!function_exists('exif_read_data')) {
            return 0;
        }
        $data = @exif_read_data($file, 'IFD0');
        return $data === false ? 0 : (int) ($data['Orientation'] ?? 1);
    }

    private function orientGd(\GdImage $source, int $orientation): \GdImage
    {
        if ($orientation >= 5 && $orientation <= 8) {
            $source = imagerotate($source, $orientation === 6 ? 270 : 90, 0);
        }
        match ($orientation) {
            2, 7 => imageflip($source, IMG_FLIP_HORIZONTAL),
            3 => imageflip($source, IMG_FLIP_BOTH),
            4, 5 => imageflip($source, IMG_FLIP_VERTICAL),
            default => null,
        };
        return $source;
    }

    private function configureImagick(Imagick $image): void
    {
        if (!$this->settings->enabled('image_preserve_exif')) {
            $image->stripImage();
        }
        $quality = $this->settings->enabled('image_lossless') ? 100 : $this->smartImagickQuality($image);
        $image->setImageCompressionQuality($quality);
        $format = strtoupper($image->getImageFormat());
        if ($format === 'PNG') {
            $image->setOption('png:compression-level', $this->settings->enabled('image_lossless') ? '9' : '7');
        } elseif (in_array($format, ['JPEG', 'JPG'], true)) {
            $image->setImageCompression(Imagick::COMPRESSION_JPEG);
            $image->setInterlaceScheme(Imagick::INTERLACE_PLANE);
        } elseif ($format === 'GIF') {
            $image->setImageCompression(Imagick::COMPRESSION_LZW);
        }
        $this->applyWatermark($image);
    }

    private function resizeImagick(Imagick $image): void
    {
        $maxWidth = $this->settings->integer('image_max_width');
        $maxHeight = $this->settings->integer('image_max_height');
        if ($maxWidth > 0 && $maxHeight > 0 && ($image->getImageWidth() > $maxWidth || $image->getImageHeight() > $maxHeight)) {
            if ($this->settings->enabled('image_smart_crop')) {
                $focus = apply_filters('wpsc_image_crop_focus', $this->detectFocus($image), $image->getImageWidth(), $image->getImageHeight());
                $focus = is_array($focus) ? $focus : ['x' => 0.5, 'y' => 0.5];
                $x = max(0.0, min(1.0, (float) ($focus['x'] ?? 0.5)));
                $y = max(0.0, min(1.0, (float) ($focus['y'] ?? 0.5)));
                $sourceWidth = $image->getImageWidth();
                $sourceHeight = $image->getImageHeight();
                $targetRatio = $maxWidth / $maxHeight;
                $sourceRatio = $sourceWidth / max(1, $sourceHeight);
                $cropWidth = $sourceRatio > $targetRatio ? (int) round($sourceHeight * $targetRatio) : $sourceWidth;
                $cropHeight = $sourceRatio > $targetRatio ? $sourceHeight : (int) round($sourceWidth / $targetRatio);
                $image->cropImage(max(1, $cropWidth), max(1, $cropHeight), (int) round(($sourceWidth - $cropWidth) * $x), (int) round(($sourceHeight - $cropHeight) * $y));
                $image->setImagePage(0, 0, 0, 0);
                $image->thumbnailImage(min($sourceWidth, $maxWidth), min($sourceHeight, $maxHeight), true);
            } else {
                $image->thumbnailImage($maxWidth, $maxHeight, true);
            }
        }
    }

    private function resizeGd(\GdImage $source, string $extension): \GdImage
    {
        $width = imagesx($source);
        $height = imagesy($source);
        $maxWidth = $this->settings->integer('image_max_width');
        $maxHeight = $this->settings->integer('image_max_height');
        if ($maxWidth <= 0 || $maxHeight <= 0 || ($width <= $maxWidth && $height <= $maxHeight)) {
            return $source;
        }
        $ratio = min($maxWidth / $width, $maxHeight / $height);
        $target = imagecreatetruecolor(max(1, (int) round($width * $ratio)), max(1, (int) round($height * $ratio)));
        imagealphablending($target, false);
        imagesavealpha($target, true);
        $background = in_array($extension, ['png', 'webp', 'avif'], true)
            ? imagecolorallocatealpha($target, 0, 0, 0, 127)
            : imagecolorallocate($target, 255, 255, 255);
        imagefilledrectangle($target, 0, 0, imagesx($target) - 1, imagesy($target) - 1, $background);
        imagecopyresampled($target, $source, 0, 0, 0, 0, imagesx($target), imagesy($target), $width, $height);
        return $target;
    }

    private function applyWatermark(Imagick $image): void
    {
        $id = $this->settings->integer('image_watermark_id');
        if ($id <= 0 || !function_exists('get_attached_file')) {
            return;
        }
        $file = get_attached_file($id);
        if (!is_string($file) || !is_file($file)) {
            return;
        }
        try {
            $info = @getimagesize($file);
            if (!$this->allowed($file) || !$info || !in_array($info['mime'], ['image/png', 'image/jpeg', 'image/webp'], true)
                || !$this->withinBudget($info[0], $info[1]) || $this->animated($file, substr($info['mime'], 6))) {
                return;
            }
            $watermark = new Imagick($file);
            $maxWidth = max(1, (int) round($image->getImageWidth() * 0.2));
            $watermark->thumbnailImage($maxWidth, 0);
            $image->compositeImage($watermark, Imagick::COMPOSITE_OVER, $image->getImageWidth() - $watermark->getImageWidth() - 20, $image->getImageHeight() - $watermark->getImageHeight() - 20);
            $watermark->clear();
        } catch (Throwable) {
        }
    }

    private function smartQuality(int $width, int $height): int
    {
        $quality = max(1, min(100, $this->settings->integer('image_quality')));
        return $width * $height > 4000000 ? max(65, $quality - 5) : $quality;
    }

    private function smartImagickQuality(Imagick $image): int
    {
        $quality = $this->smartQuality($image->getImageWidth(), $image->getImageHeight());
        try {
            $sample = clone $image;
            $sample->setIteratorIndex(0);
            $sample->thumbnailImage(64, 64, true, true);
            $colors = $sample->getImageColors();
            $sample->clear();
            if ($colors < 256) {
                return max(60, $quality - 4);
            }
            if ($colors > 2000) {
                return min(95, $quality + 2);
            }
        } catch (Throwable) {
        }
        return $quality;
    }

    /** @return array{x: float, y: float} */
    private function detectFocus(Imagick $image): array
    {
        try {
            $probe = clone $image;
            $probe->setIteratorIndex(0);
            $probe->thumbnailImage(12, 12, true, true);
            $probe->transformImageColorspace(Imagick::COLORSPACE_GRAY);
            $probe->edgeImage(1.0);
            $width = max(1, $probe->getImageWidth());
            $height = max(1, $probe->getImageHeight());
            $best = 0.0;
            $bestX = 0.5;
            $bestY = 0.5;
            foreach ($probe->getPixelIterator() as $y => $row) {
                foreach ($row as $x => $pixel) {
                    $edge = (float) $pixel->getColorValue(Imagick::COLOR_RED);
                    $centerWeight = 1.0 - 0.2 * (abs(($x / max(1, $width - 1)) - 0.5) + abs(($y / max(1, $height - 1)) - 0.5));
                    $score = $edge * $centerWeight;
                    if ($score > $best) {
                        $best = $score;
                        $bestX = $x / max(1, $width - 1);
                        $bestY = $y / max(1, $height - 1);
                    }
                }
            }
            $probe->clear();
            return ['x' => max(0.0, min(1.0, $bestX)), 'y' => max(0.0, min(1.0, $bestY))];
        } catch (Throwable) {
            return ['x' => 0.5, 'y' => 0.5];
        }
    }

    private function imagickAvailable(): bool
    {
        return extension_loaded('imagick') && class_exists(Imagick::class);
    }

    private function allowed(string $file, bool $deleting = false): bool
    {
        if (str_contains($file, "\0") || str_contains($file, '://') || is_link($file)
            || !isset(self::FORMATS[strtolower(pathinfo($file, PATHINFO_EXTENSION))])) {
            return false;
        }
        $real = realpath($file);
        if ($real === false && $deleting && ($directory = realpath(dirname($file))) !== false) {
            $real = $directory . DIRECTORY_SEPARATOR . basename($file);
        }
        if ($real === false || (!$deleting && !is_file($real))) {
            return false;
        }
        foreach ($deleting ? [] : $this->settings->strings('image_exclusions') as $pattern) {
            if ($pattern !== '' && str_contains(str_replace('\\', '/', $real), str_replace('\\', '/', $pattern))) {
                return false;
            }
        }
        $roots = [realpath(WP_CONTENT_DIR)];
        foreach ($this->settings->strings('image_custom_folders') as $folder) {
            $roots[] = realpath($folder);
        }
        foreach (array_filter($roots, 'is_string') as $root) {
            if ($real === $root || str_starts_with($real, rtrim($root, '/\\') . DIRECTORY_SEPARATOR)) {
                return true;
            }
        }
        return false;
    }

    private function recordStats(int $saved, int $variants): void
    {
        $stats = get_option(self::STATS_OPTION, []);
        $stats = is_array($stats) ? $stats : [];
        $stats['processed'] = (int) ($stats['processed'] ?? 0) + 1;
        $stats['bytes_saved'] = (int) ($stats['bytes_saved'] ?? 0) + $saved;
        $stats['variants'] = (int) ($stats['variants'] ?? 0) + $variants;
        $stats['last_run'] = current_time('mysql');
        update_option(self::STATS_OPTION, $stats, false);
    }
}
