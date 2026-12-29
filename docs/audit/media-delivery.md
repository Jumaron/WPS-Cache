# Media delivery

## What to use

Start with WordPress image metadata, responsive markup and browser loading hints. Use local conversion when measured byte savings justify the extra storage. Turn on adaptive generation when the sizes the theme emits are inadequate and the host can handle cold image requests. Background deferral, external embed facades and avatar localization depend on page design, script policy and the site's data-sharing preferences.

## Attachment lifecycle

- `ImageOptimizer` owns the WordPress hooks. It loads the [processor and codec checks](image-processing.md) on demand. After upload, manual runs and restoration, refresh the actual width, height and file size. Only update stored metadata when it changed. Process the configured thumbnail sizes and leave others alone. Remove owned generated files on attachment deletion.
- `AttachmentBatch` advances by attachment ID. A saved numeric offset is converted at the first successful batch. Background work uses a site-specific nonblocking lock and primes post metadata for a bounded set. Save progress after each item. Limit batches to 100 and check a 15-second deadline between items. A single slow decode can exceed that target. Completion clears the schedule. Re-enabling the job after disabling starts a new pass.
- `UploadPaths` reuses one upload directory lookup per instance, handles absolute and root-relative URLs, drops query and fragment text for local lookups and rejects out-of-scope paths. Remote-only originals need a provider-specific workflow.

## Visitor requests

- `MediaOptimizer` preserves explicit loading choices and considers measured and pre-existing high priority images before applying a lazy threshold. Avoid competing lazy and high priority hints. [WordPress loading guidance](https://developer.wordpress.org/reference/functions/wp_get_loading_optimization_attributes/). Prime dimension lookups in batches, memoize missing files and repeated responsive metadata, and prefer an embedded attachment ID. Leave existing picture markup, scripts and templates alone.
- `ImagePreload` carries sizes and responsive candidates through to a single image hint. `NextGenImageDelivery` emits a format only if matching variants exist for the complete candidate list. Keep the original fallback and align the preload. Partial or ambiguous lists keep native delivery. Check cache storage and CDN synchronization when regenerating formats.
- `AdaptiveImageService` signs upload-relative paths, widths, quality and source versions. Cap widths at the source. Validate the signature and local file before selecting a supported representation. Honor refused formats and vary redirects on Accept. Only a current version receives a reusable redirect. Publish the generated file from a temporary sibling and reuse it on subsequent requests. A cold request still boots WordPress and pays for encoding.
- For optional [video loading](https://developer.mozilla.org/en-US/docs/Web/HTML/Reference/Elements/video), preserve explicit settings and autoplay. A facade keeps the original iframe in an inert template and a navigable link. Activation moves that frame into the page. A deferred background changes only the URL token using a CSS variable, retaining position, color and sizing. Restore without reconstructing the URL in JavaScript. Check inline-script restrictions and exclude important visible backgrounds from this technique by leaving it off where necessary.
- `GravatarCache` serves a local file or returns the original URL immediately. Queue cold and expired official avatar URLs at shutdown. Keep up to 128 and fetch six at a time with size, type and status checks. Serve an existing local file during refresh. Cold pages may still contact Gravatar. Cron and outbound connectivity are necessary for localization.

## Evidence

In Chromium, the generated background maintained its centered cover position with one normal observer run, one run without IntersectionObserver and one with JavaScript disabled. The iframe stayed inert until activation and preserved the original referrer policy when activated. External frame and image URLs were intercepted locally.

The [local WordPress fixture](../../tests/WordPress/media.php) exercises a real attachment, repeat optimization, delivery with AVIF, WebP and JPEG, adaptive redirects, changed signatures, unavailable formats, metadata, exact restoration and deletion. The PHP suites cover incomplete responsive sources, loading priority, background shorthand, embed fallback, missing files, legacy progress and avatar queue behavior. External networks and codecs require the [staging checks](../STAGING.md).
