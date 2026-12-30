# One-click recommendations

The dashboard uses the same 15 targets as the setting badges. Expand **Review changes** for the list. **Apply recommendations** saves immediately. The server checks plugin ownership again when processing the request. Use **Tools → Presets and rollback → Restore previous settings** to undo the last save.

## OpenLiteSpeed verification in 0.4.0-dev.22

The local Docker installation ran OpenLiteSpeed 1.9.6, PHP 8.4, WordPress 7.2, WooCommerce 11.4.2 and LiteSpeed Cache 7.9.6. Redis 8.12.2 and Memcached 1.6.47 ran concurrently. WPS Cache used one persistent object backend at a time.

| Test | Result |
| --- | --- |
| LiteSpeed page cache and selected optimization modules, WPS Redis | 4 on, 4 off, 7 skipped. Exact rollback. All 75 object-cache checks passed. |
| Same LiteSpeed settings, WPS Memcached | 4 on, 4 off, 7 skipped. Exact rollback. All 71 object-cache checks passed. |
| LiteSpeed active with overlapping modules disabled | 8 on, 7 off. The first anonymous request returned a WPS MISS and the second a HIT. |
| Enable LiteSpeed page caching in another tab after the preview | The old dashboard showed 15 changes. The server applied 14, skipped the newly locked page cache and preserved its saved value. |

To reproduce on a disposable site, start with all 15 marked settings opposite their targets. Enable media offload before setting its child preference. Use LiteSpeed's settings UI to enable page caching, CSS minification and combining, lazy images, missing dimensions and editor Heartbeat control. Check the preview and submit from the WPS dashboard. Repeat the POST to verify only one history entry exists. Restore from Tools and compare the entire saved option with its original value.

During both backend runs a test-only footer marker reflected the effective JavaScript minification and responsive image settings. Both started off, changed to on and returned to off. Following each save and rollback the first anonymous request had fresh markup and a LiteSpeed MISS. The second returned the same state and a HIT. An independently seeded object-cache key survived both operations. Chromium checked the preview at 320, 390, 768 and 1440 pixels in light and dark mode.

WordPress 7.2 reported a missing script dependency when admin Heartbeat was explicitly disabled before applying recommendations. WPS now skips the dependent session dialog on affected screens. Chromium verified that both the Heartbeat API and the dialog returned after the recommendations enabled Heartbeat. The dependency notice did not recur.

### Test environment limits

- Changing the LiteSpeed page-cache flag directly in the database bypassed its native purge and left old HTML in the server cache. Switching through the LiteSpeed settings screen purged correctly. WPS does not force a purge of a disabled provider.
- Two browser requests timed out during repeated trials. OpenLiteSpeed logged LSAPI delivery timeouts. The test server was gracefully restarted before the final backend runs. No worker limits were changed.
- The site used loopback with external HTTP blocked. QUIC.cloud and WordPress update checks were unavailable.

## Apache verification in 0.4.0-dev.21

WordPress 7.2 ran on Apache 2.4.58 with WooCommerce 11.4.2. Each case started with all 15 marked settings opposite their targets. For each row, a Chromium session submitted the dashboard form, then restored the previous settings through Tools. A separate WordPress process compared the entire stored profile after each action. Each save produced one history entry and each rollback restored the original profile.

| Active provider | Turned on | Turned off | Skipped |
| --- | ---: | ---: | --- |
| No competing provider | 8 | 7 | None |
| LiteSpeed Cache 7.9.6 | 4 | 4 | Page cache, CSS minification and combining, lazy images, image dimensions, admin and editor Heartbeat controls |
| W3 Total Cache 2.11.1 | 5 | 6 | Page cache, image lazy loading, JavaScript minification and combining |
| Redis Object Cache 3.1.2 | 8 | 7 | None. The Redis drop-in retained its checksum and stayed connected. |

These counts depend on the enabled modules and the starting settings. The local IP could not use QUIC.cloud services. The tests covered WordPress plugin ownership on Apache. They did not exercise server-side LiteSpeed delivery.

## Additional checks

- The baseline, LiteSpeed and W3 Total Cache previews fit in light and dark mode at 320, 390, 768 and 1440 pixels.
- An invalid nonce returned HTTP 403. A GET request with a valid nonce returned HTTP 405. A repeated POST with extra fields caused no profile or history changes.
- On a network-managed multisite installation the dashboard hid the action. An isolated controller test also verified the server rejects changes under network management.
- WordPress logged a missing Heartbeat dependency for the authentication check while the deliberately inverted profile disabled admin Heartbeat. The recommendation turns that blocking option off when unlocked.
- All 138 ZIP entries matched the installed files and workspace sources.
