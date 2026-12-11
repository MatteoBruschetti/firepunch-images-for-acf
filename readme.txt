=== FirePunch | Instant AVIF & WebP images for Advanced Custom Fields developers ===
Contributors: matteobruschetti
Tags: acf, webp, avif, images, performance
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 2.5.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Automatic AVIF and WebP optimization for WordPress content, ACF fields and custom themes.

== Description ==

**FirePunch** creates **AVIF** and **WebP** versions of eligible Media Library images in the background, including images uploaded before installation. It keeps your originals and saves a new variant only when it is smaller than its source.

FirePunch automatically optimizes eligible images in Gutenberg blocks, classic editor content and Advanced Custom Fields (ACF) WYSIWYG fields. In custom themes, pass the attachment ID to the WordPress function `wp_get_attachment_image()` or to FirePunch’s dedicated helper, `firepunch_img()`. ACF is optional.

= Display an ACF image in your theme =

Set the ACF Image field’s **Return Format** to **Image ID**. Paste either example into your theme template where the image should appear, and replace `hero_image` with your field name.

**Using WordPress:** FirePunch automatically optimizes the output of `wp_get_attachment_image()` when variants are available.

    <?php
    $image_id = get_field( 'hero_image' );
    if ( $image_id ) {
        echo wp_get_attachment_image( $image_id, 'large' );
    }
    ?>

**Using FirePunch:** This example uses `firepunch_img()` while FirePunch is active and falls back to WordPress if you deactivate the plugin.

    <?php
    $image_id = get_field( 'hero_image' );
    if ( $image_id ) {
        if ( function_exists( 'firepunch_img' ) ) {
            echo firepunch_img( $image_id, 'large' );
        } else {
            echo wp_get_attachment_image( $image_id, 'large' );
        }
    }
    ?>

If your field returns an **Image Array**, use `$image_id = get_field( 'hero_image' )['ID'] ?? 0;` in either example.

### How does it work?

https://www.youtube.com/watch?v=oEg8D7W3K1U

1. **Automatic conversion:** FirePunch generates smaller AVIF and WebP variants in the background for eligible uploads and images already in the Media Library.
2. **Variant filenames:** FirePunch saves variants alongside the original media, usually as `image.jpg.avif` and `image.jpg.webp`. If a name is occupied, FirePunch publishes its variant under a unique filename and uses that URL in the picture markup.
3. **Effortless Theme Integration:**  Simply call them inside your custom theme using the standard WordPress function `wp_get_attachment_image()` or the plugin's dedicated helper function `firepunch_img()`.
4. **Smart HTML5 Fallback:** The plugin automatically rewrites the frontend output into a robust `<picture>` tag. The browser picks a supported format from the complete AVIF and WebP sources and falls back to the original. WebP comes first when it saves bytes at one or more widths without increasing any of the other widths.

### Key Features:
* **Asynchronous Background Processing:** A persistent queue runs through WP-Cron and can be woken by Action Scheduler when available. It saves progress after each file, so an interrupted job can resume.
* **Smart Hybrid Engine:** Tries ImageMagick first for premium encoding and seamlessly falls back to GD when necessary, dynamically boosting memory limits to prevent crashes on large files.
* **Automatic fallback and repair:** FirePunch checks the local files referenced by its picture markup. When a file disappears, it leaves out that format and queues the missing variant for background repair after rendering.
* **Modern HTML5 Rewriting:** Utilizes the native `WP_HTML_Tag_Processor` (introduced in WP 6.2) to safely rewrite `<img>` tags into multi-source `<picture>` structures.
* **Automatic content coverage:** Optimizes eligible Media Library images in Gutenberg, the classic editor and ACF WYSIWYG. Preserves links, captions, existing pictures and native lightboxes.
* **Conversion controls:** Set WebP and AVIF quality, choose intermediate sizes and switch content optimization on or off under **Settings → FirePunch → Settings**.
* **HTTP diagnostics and optional server delivery:** Verify real AVIF and WebP responses, then optionally serve variants at eligible original JPEG and PNG URLs.
* **Automatic Cleanup:** When an image is deleted from the media library, all associated AVIF and WebP variants are permanently removed, featuring path traversal protection.
* **Zero ACF Dependencies:** Built 100% WordPress-native with absolutely no reliance on Advanced Custom Fields, making it perfectly compatible with any custom theme workflow.

== Installation ==

1. In your WordPress dashboard, go to **Plugins → Add New Plugin**, search for **FirePunch**, then click **Install Now** and **Activate**.
2. Open **Settings → FirePunch → Server** and click **Run HTTP self-test** to check which formats your server can generate and serve.
3. FirePunch processes new uploads and existing Media Library images in the background. Open **Settings → FirePunch → Media Library** to see conversion totals or follow a library check as it runs.
4. To check a specific image, open **Media → Library** and switch to list view. The **FirePunch** column shows its conversion status and the size savings for each available format.

For manual installation, upload the `firepunch-images-for-acf` folder to `/wp-content/plugins/`, activate FirePunch from the **Plugins** screen, then follow steps 2–4.

== Developer Guide (Custom Themes & ACF) ==

The **Guide** tab under **Settings → FirePunch** includes a video tutorial, theme integration examples and steps for checking generated images.

This plugin offers total flexibility for custom theme development. You can display optimized images using three different approaches:

= 1. Native Automatic Integration =
If your theme already uses standard WordPress functions, you do not need to change a single line of code. The plugin automatically filters the output and injects the AVIF/WebP sources:

    <?php echo wp_get_attachment_image( $attachment_id, 'large' ); ?>

= 2. Using the Helper Function firepunch_img() =
If you need granular control—such as stripping away default WordPress layout classes or easily overriding loading behavior—use the plugin's global helper function:

    <?php echo firepunch_img( $attachment_id, $size, $attr ); ?>

Since version 2.2.5 the canonical name of this function is `firepunch_img()`. The original name `wp_avif_img()` is still available and behaves identically, so no existing template needs to change: the `wp_` prefix is reserved for WordPress core, and the new name avoids any future collision. Both names accept the same arguments.

* **$attachment_id** (int): The attachment ID of the image (Required).
* **$size** (string|array): The requested image size ('thumbnail', 'medium', 'large', 'full'). Default: 'full'.
* **$attr** (string|array): Simplifies attributes. You can pass 'lazy' or 'eager' directly as a string, or supply a custom HTML attribute array.

Practical Examples:

    // Standard output in 'large' size with native lazy loading
    echo firepunch_img( $image_id, 'large', 'lazy' );

    // Advanced output with custom CSS classes and specific Alt text
    echo firepunch_img( $image_id, 'full', array(
        'class' => 'hero-banner-image',
        'alt'   => 'Optimized hero cover background'
    ) );

= 3. Advanced Custom Fields (ACF) Integration =
The plugin needs the attachment ID. With the ACF **Return Format** set to **Image ID** pass the field value directly; with **Image Array**, the default shown below, read its `ID` key. The array also keeps a plain HTML fallback available in case the plugin is deactivated. In your template file, write:

`
<figure>
   <?php if($acf_img_field): ?>
      <?php if ( function_exists('firepunch_img') ) {
         $img_id = $acf_img_field['ID'];
         echo firepunch_img($img_id, 'large', 'lazy');
      } else { ?>
         <img loading="lazy" src="<?php echo esc_url($acf_img_field['url']); ?>" alt="<?php echo esc_attr( $acf_img_field['alt'] ); ?>" />
      <?php } ?>
   <?php endif; ?>
</figure>
`


== Frequently Asked Questions ==

= Why do I still see a JPG or PNG? =
By default, FirePunch keeps the original `<img>` inside `<picture>` as a fallback. You can see `<img src="photo.jpg">` in the page even when the browser displays an AVIF or WebP. To see which format it downloaded, open your browser’s **Network** panel, reload the page, select the image request and check the response’s `Content-Type`. With optional server delivery enabled, a request for `photo.jpg` can return `image/avif` or `image/webp` at that same URL.

If the browser downloaded the original, check the image’s status in **Media → Library** (list view). Conversion may still be queued. FirePunch keeps a variant only when the server can encode it and the result is smaller than the source. For responsive images, FirePunch offers a format only when every width in the image’s `srcset` has that variant. For example, if the small AVIF is missing but every width has a WebP, the browser can still use WebP.

= Is the plugin retroactive? Does it optimize existing media library images? =
Yes. Starting with 2.3, the background worker scans the existing Media Library in batches and reuses verified variants recorded by FirePunch. On upgrade, the worker regenerates variants that have no ownership record. Existing files of uncertain ownership stay on disk, which can increase storage usage during and after the upgrade. Open **Settings → FirePunch → Media Library** to see progress or start a fresh scan and retry failed conversions. In the Media Library list, the **FirePunch** column shows each image's status and savings by format.

The **Media Library** tab shows when FirePunch is waiting for the background worker, checking the library or converting queued images. The progress bar and counts update automatically. Open **Queue diagnostics** to see how long the oldest queued job has been waiting. Once the queue is clear, choose **Check library and retry failed images** to check existing variants and retry failures. **View failed images** opens the corresponding Media Library entries. WP-Cron or Action Scheduler can keep the job running after you leave. If the tab takes over, keep it open to run the remaining batches.

WP-CLI can convert media directly, including on sites where WP-Cron is disabled.

    wp firepunch convert --missing
    wp firepunch convert --all --ids=42,91

`--missing` is the default. It checks for missing or outdated variants and retries failures. `--all` forces re-encoding. Omit `--ids` to process the entire library. Background conversion requires a running WP-Cron or Action Scheduler runner.

= How do I verify if images are being served in AVIF or WebP? =
Under **Settings → FirePunch → Server**, select **Run HTTP self-test**. FirePunch converts temporary JPG and PNG samples to WebP and AVIF with the same conversion pipeline as the Media Library. Each row shows whether FirePunch generated a smaller variant and whether it could retrieve that file from the public uploads URL. Expand **HTTP details** to inspect the response status, Content-Type and cache headers.

On the frontend, inspect the image request in your browser’s Network panel. For picture markup, check the selected variant URL. With server delivery enabled, check the Content-Type of the original URL.

= What happens if my hosting server doesn't support AVIF? =
No crashes or errors will occur. The plugin performs environment capability checks. If your server environment only supports WebP, it will generate WebP variants exclusively. If the server libraries support neither next-gen format, it will perform a clean fallback to the original JPEG/PNG files.

= Does it automatically process images added via the Gutenberg Block Editor? =
Yes. The same optimization covers Image, Gallery, image-based Cover and Media & Text blocks, classic content and ACF WYSIWYG fields. FirePunch adds picture markup after WordPress builds the responsive image attributes. Each format is offered only when all candidates in the `srcset` have a registered variant. Existing pictures, external images and core lightboxes retain their markup.

The content switch controls HTML rewriting. Standalone theme calls to `firepunch_img()` and `wp_get_attachment_image()` still work. CSS backgrounds and raw URLs can benefit from optional server delivery when they point to eligible local uploads.

= How are settings changes applied? =
The defaults are quality 70 for both WebP and AVIF, all intermediate sizes and content optimization enabled. Full-size images are always considered. The `firepunch_variant_quality` and `firepunch_variant_image_sizes` filters take precedence over the saved values. Quality and size changes restart the library scan and use the persistent background queue.

= How are animations and remote uploads handled? =
FirePunch leaves animated PNG and WebP attachments in their original format. The worker retires previously generated static variants when it next processes the image. WordPress or a theme can still request an independently generated static crop.

For uploads on a different host, FirePunch requires explicit permission before publishing variant URLs. A pull CDN that mirrors the entire uploads directory can opt in using `firepunch_variant_url_allowed`. Scope the filter to the CDN host and return true only when the integration serves the generated files, including collision-safe filenames and their version query strings.

= How can I invalidate a page or CDN cache after conversion? =
FirePunch adds an `fpv` query parameter derived from the bytes of each variant in a picture source. Configure your image cache to include this parameter in its cache key. The `firepunch_variants_published` action receives the attachment ID and the publication records grouped by relative source path and format after the worker saves the completed conversion and updates the server index. Use this action to purge cached pages that reference the attachment and any affected CDN entries. Existing cached HTML needs a purge or its normal expiration. Negotiated responses use the original URL and continue to send `Vary: Accept` and `Cache-Control: no-store`.

= How do I enable optional server delivery? =
In **Settings → FirePunch → Server**, choose the **Server mode** and select **Verify and apply**. For Apache and LiteSpeed, FirePunch manages its marked block in the uploads directory’s `.htaccess`. For nginx, adapt the displayed snippet to your public uploads location and PHP-FPM address, retain existing access rules, run `nginx -t` and reload nginx before verifying.

Server delivery is for public JPEG and PNG files in a single site’s local uploads root or standard year/month folders. Apache folders with their own `.htaccess` continue to use their existing rules. The mode stays off until the site passes the HTTP checks for negotiation, fallback, freshness and caching. The background queue prepares existing attachments for server delivery after activation. FirePunch retains original URLs for covered images and serves the original whenever it has no verified variant matching the request.

Server delivery honors the client’s explicit Accept preferences and uses the smaller available variant when qualities tie. Negotiated responses carry `Vary: Accept` and `Cache-Control: no-store`, including original fallbacks. Configure any CDN or reverse proxy to honor those headers and clear earlier cached responses for the affected URLs. Repeat **Verify and apply** after cache or server changes. Set the mode to **Disabled** to restore direct delivery. The nginx snippet can then be removed from the server configuration.

= Will I lose my converted image files if I deactivate or uninstall the plugin? =
The AVIF and WebP files stay in uploads. Deactivation pauses conversion, preserves progress and turns off server delivery. Uninstalling removes FirePunch’s settings, queue and URL index.

== Screenshots ==

1. Frontend HTML inspection showing the original img tag safely wrapped inside a next-gen picture tag with AVIF and WebP sources.
2. Mirror file variants successfully generated in the background inside the standard WordPress uploads folder.

== Changelog ==

= 2.5.1 =
* Uses quality 70 by default for both WebP and AVIF. Previously saved quality settings still apply.
* Shows live progress for automatic and manual library checks, with separate waiting, scanning and conversion states. The retry button returns when the work is complete.
* Reuses library counts between checks, slows polling when progress is unchanged and loads the age of the oldest queued job on demand.
* Places System Requirements first in the Server tab, with status icons for Imagick and GD, and adds a flame icon to the attachment variants heading.

= 2.5.0 =
* Adds Settings, Media Library, Server and Guide tabs. Library checks show live progress, failed images and worker activity.
* Shows full-size WebP and AVIF status, size savings and recorded quality in attachment details. Local and public delivery checks report separately.
* Tests JPG and PNG conversion to each format and reports generation and HTTP delivery separately.
* Preserves animated PNG and WebP files, retries with another available encoder after an error and checks remote uploads before offering variant URLs.
* Improves format selection, responsive crop lookup and cache invalidation when variants change.

= 2.4.2 =
* Adds installation steps and two ACF template examples. Explains how to check which image format the browser downloaded and corrects the 2.2.5 release notes.

= 2.4.1 =
* Protects Media Library files when a variant filename is already in use. FirePunch publishes the new variant under a unique name and limits cleanup to verified files it owns.
* Keeps images visible when a published variant disappears. The picture markup offers available formats and the worker rebuilds the missing files.

= 2.4.0 =
* Optimizes eligible Media Library images in Gutenberg, the classic editor and ACF WYSIWYG while preserving links, captions, Gallery crops, existing pictures and native lightboxes.
* Adds WebP and AVIF quality, size selection and a content switch. The persistent queue applies conversion changes in the background.
* Adds an on-demand HTTP self-test that reports encoding, status, MIME type and cache headers for both formats.
* Adds opt-in server delivery for public JPEG and PNG URLs, with reversible Apache/LiteSpeed configuration and a verified nginx setup. Negotiation honors Accept quality values and checks the published variants against the current source.

= 2.3.0 =
* Converts existing Media Library images in background batches, with progress and retry controls in Settings → FirePunch.
* Adds `wp firepunch convert` for direct library conversion and an attachment column with status and savings per format.
* Uses a persistent per-image queue that recovers unfinished work. WebP is processed before AVIF and each variant is published atomically.
* Stores conversion progress separately from WordPress attachment metadata. The frontend reads the saved results.
* Removes FirePunch's queue data on uninstall and preserves generated image files.

= 2.2.6 =

This release fixes several cases in which the picture tag could show a broken image, and corrects three statements of the 2.2.5 changelog that did not match what the code did.

Fixes:

* Images no longer break when a variant is missing. When a source in the picture tag points to a file that does not exist, the browser shows a broken image instead of falling back to the original. This could happen with crops that have no srcset (thumbnails and custom crops with their own proportions) whose variant was discarded, excluded or not yet generated, after editing an image in the WordPress image editor, and when images are served from an offload service or a CDN. Every variant URL is now checked against the variants registered for that exact file, and only URLs of the local uploads folder without a query string are extended.
* A format is now offered only when every width listed in the srcset has it. A partially converted image used to force the browser to choose among the few converted widths, downloading a blurry small image on desktop or an oversized one on mobile.
* The compression quality is now actually applied. When converting to another format WordPress resets the quality to its own default, so the AVIF quality 60 announced in 2.2.5 was never used: AVIF files were still encoded at 82, WebP at 86, and the `firepunch_variant_quality` filter had no effect. Newly converted AVIF files are noticeably lighter. Variants that already exist are not regenerated.
* Images edited in the WordPress image editor (crop, rotate, scale, restore original) are now converted. The editor saves new files without regenerating the attachment metadata, so they never received variants, and the picture tag could point to variants of the previous file. The 2.2.5 changelog stated that this case was handled: it was not.
* Replacing an image with a file of the same name, for example with Enable Media Replace, now regenerates its variants. Browsers supporting AVIF or WebP kept receiving the previous image.
* A background conversion no longer overwrites changes made to the attachment metadata while it was running.
* Images loaded by the theme through admin-ajax.php ("load more" buttons, filters, infinite scroll) now get the picture tag too.
* The diagnostics page now recognizes the hybrid setup, ImageMagick for WebP and GD for AVIF, which it used to report as partial optimization.
* Correction to the 2.2.5 changelog: PDF previews are not converted, and were not converted in 2.2.5 either.

Developer notes:

* New `firepunch_variant_url_allowed` filter. By default variants are offered only for images served from the local uploads folder; a pull CDN that mirrors the whole uploads folder, variants included, can return true to keep the picture tag.
* The picture tag is now written without whitespace between its elements, which in inline layouts could add a visible gap.
* The FAQ about existing images has been corrected: they are converted when their thumbnails are regenerated, not on the first page view.
* Automated tests: `tests/bin/install-wp.sh` installs a throwaway WordPress on SQLite, then `phpunit` runs the suite. Tests and the WordPress.org Plugin Check now run on every push, and a release is deployed only if they pass.

= 2.2.5 =

Behavior changes worth knowing before you update:

* GIF images are no longer converted. Imagick and GD write only the first frame into WebP and AVIF, so inside the picture tag the browser preferred a still image over the animated original and the animation was lost. The plugin has always documented JPG and PNG as its scope, and now the code matches the documentation.
* Introduced the `firepunch_variant_quality` filter and set the intended AVIF quality to 60. WordPress still used quality 82 for AVIF and 86 for WebP during conversion in 2.2.5. Starting with 2.2.6, new conversions use the configured quality.
* A generated variant is now kept only when it is genuinely lighter than the source image. On small PNGs, logos, icons and tiny crops a next-gen variant can end up larger than the original, and the browser would still have chosen it, downloading more bytes than doing nothing at all. Such variants are now discarded. This applies to newly generated files only: variants already sitting in your uploads folder are left untouched.
* The picture tag is no longer injected in the WordPress admin, in REST API responses or in RSS feeds. It is only useful while the theme renders the page, and elsewhere it could break code that expects a single img tag.

Fixes:

* Fixed a race condition that could permanently stop a newly uploaded image from ever receiving a picture tag. If a visitor loaded the image while the background conversion was still running, the frontend could write "no variants available" over the values the background job had just saved, and the result was never checked again.
* Regenerating thumbnails now removes variants for obsolete sizes. Version 2.2.6 extended cleanup and conversion to images cropped, rotated, scaled or restored in the WordPress image editor.
* Variants belonging to image edits stored in the attachment backup sizes are now deleted together with the attachment.
* The metadata filter can no longer stay detached when a conversion fails. With Action Scheduler, which processes a whole batch in a single request, one failure used to disable the picture tag for every remaining image in that batch.
* The uploads directory containment check is now case insensitive on Windows, where a mismatched drive or folder case could silently disable the entire plugin.
* FirePunch skips background conversion for archives, audio and video uploads. PDF previews were also excluded from conversion in 2.2.5.
* Conversions interrupted by a PHP timeout are now picked up and finished. On shared hosting a background run could be killed halfway through a large image, leaving some sizes without variants and nothing to restart them. The plugin now marks a run as started, and an hourly check re-queues anything that never reached the end, resuming from where it stopped. After three incomplete attempts an image is left alone instead of being retried forever. The scheduled check is removed when you deactivate the plugin.
* Fixed the markup of the settings page: three section headings were closed with the wrong tag, and the verification steps list sat inside a paragraph, which made the browser drop its intended styling.
* Fixed the spacing of background jobs during bulk uploads. The queue spaces conversions ten seconds apart, but the value tracking the queue position expired after one hour, so any queue longer than an hour lost its place and every following job piled onto the same moment: exactly the burst the spacing exists to prevent. The queue position now lives as long as the queue itself, and the queue can no longer be pushed more than six hours into the future, so the last images of a large import are not left waiting for days.

Performance:

* The frontend no longer writes to the database while rendering the page. Detecting variants for older media used to run a database update per image inside the visitor's response; those writes now happen after the response has been sent.
* The memory limit is raised before the primary image library opens the file, instead of only inside the GD fallback, which is exactly where large PNG files were most likely to exhaust the available memory.
* New `firepunch_variant_image_sizes` filter to restrict which registered image sizes get converted. A typical installation registers 12 to 18 sizes, which means up to about 38 encodings per upload, and most of them never end up in a picture tag. Restricting this list is also the most effective way to avoid timeouts on slower hosting.
* The per-request cache used while detecting variants for older media is now capped, so a long running process such as `wp media regenerate` cannot grow it without limit.

Developer notes:

* New global function `firepunch_img()`, the correctly prefixed canonical name. `wp_avif_img()` keeps working as an alias, so no template change is required.
* Conversion failures are now written to the error log when WP_DEBUG is enabled, so "this server cannot produce AVIF" and "the conversion failed" are no longer indistinguishable.
* The tutorial video on the settings page now loads from the privacy friendly youtube-nocookie.com domain, and only once it scrolls into view.
* The plugin file now declares "Requires at least: 6.2", matching what readme.txt has always stated, so WordPress warns you before installing on an older release instead of letting the picture tag silently stop working.
* Removed a dead regular expression HTML parser. `WP_HTML_Tag_Processor` has been part of WordPress core since 6.2, the minimum version this plugin requires, so the fallback branch could never run: about 35 lines of hand written HTML parsing that carried maintenance and review cost for nothing.
* Release hygiene: .DS_Store files are no longer shipped inside the plugin package, and the deploy workflow pins the release action to a fixed commit.

= 2.2.4 =
* Extended the path traversal protection to the variant generation routine, so conversions are written only inside the uploads directory.
* Newly registered image sizes are now detected on existing media instead of being permanently excluded from the picture tag.
* Faster picture tag rendering: variant lookup for srcset candidates now uses an index instead of rescanning every registered image size for each candidate.

= 2.2.3 =
* Hardened the path traversal protection used during variant cleanup: the containment check no longer matches sibling directories sharing the uploads prefix, and is now separator and case normalized for Windows hosts.
* Reduced database writes and disk I/O on the frontend: variant detection for legacy media is now cached per request and persisted only once per attachment, guarded against concurrent duplicate writes on servers with a persistent object cache.
* Runtime-only metadata changes made by other plugins are no longer written permanently to the database when caching variant availability.
* Replaced the temporary filter removal with a re-entrancy guard, so the metadata filter can no longer stay detached if a save fails mid-process.

= 2.2.2 =
* readme.txt fix

= 2.2.1 =
* readme.txt fix

= 2.2 =
* readme.txt YT video

= 2.1 =
* Added admin page to show current settings, plugin status and some debug information to diagnose issues.
* Fixed blurry header banner on desktop screens.
* Updated readme.txt documentation.

= 1.2 =
* Replaced the old regex parser with the native WP_HTML_Tag_Processor API for robust and safe HTML rewriting.
* Resolved a potential PHP Warning in the file cleanup method caused by manually deleted upload subdirectories.
* Optimized readme markup syntax for 100% compliance with the WordPress.org validator.

= 1.1 =
* Introduced the hybrid conversion workflow (Imagick + GD) featuring dynamic memory allocation adjustments for heavy PNG files.

= 1.0 =
* Initial plugin release.

== Upgrade Notice ==

= 2.3.0 =
Starts a background scan of your existing Media Library. Monitor progress in Settings → FirePunch or use WP-CLI to convert selected attachments.

= 2.2.6 =
Fixes cases in which the picture tag showed a broken image (crops without srcset, images edited in the WordPress editor, CDN and offload URLs), applies the announced AVIF quality for real, and converts edited and replaced images again. Recommended update.

= 2.2.5 =
Fixes a race that could leave new uploads without a picture tag and resumes conversions after timeouts. GIFs are excluded from conversion to preserve animation. Variants larger than the original are discarded. Recommended update.

= 1.2 =
This update introduces native core WP_HTML_Tag_Processor support, making HTML rewriting exponentially more stable and compatible with third-party plugins. Highly recommended update.
