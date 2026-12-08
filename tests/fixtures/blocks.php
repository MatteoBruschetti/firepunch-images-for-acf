<?php
/**
 * Gutenberg's serialized block markup, with IDs and URLs from the test library.
 */
function firepunch_test_image_blocks( $first, $second, $third ) {
	$first_url  = esc_url( wp_get_attachment_url( $first ) );
	$first_crop = esc_url( wp_get_attachment_image_url( $first, 'thumbnail' ) );
	$second_url = esc_url( wp_get_attachment_url( $second ) );
	$third_url  = esc_url( wp_get_attachment_url( $third ) );

	return array(
		'gallery' => <<<HTML
<!-- wp:gallery {"linkTo":"none","columns":3} -->
<figure class="wp-block-gallery has-nested-images columns-3 is-cropped"><!-- wp:image {"id":$first,"sizeSlug":"thumbnail","linkDestination":"none"} -->
<figure class="wp-block-image size-thumbnail"><img src="$first_crop" alt="Unlinked gallery image" class="wp-image-$first"/><figcaption class="wp-element-caption">Image caption</figcaption></figure>
<!-- /wp:image -->

<!-- wp:image {"id":$second,"sizeSlug":"large","linkDestination":"media"} -->
<figure class="wp-block-image size-large"><a href="$second_url"><img src="$second_url" alt="Linked gallery image" class="wp-image-$second"/></a></figure>
<!-- /wp:image -->

<!-- wp:image {"id":$third,"sizeSlug":"large","linkDestination":"none","lightbox":{"enabled":true}} -->
<figure class="wp-block-image size-large"><img src="$third_url" alt="Lightbox gallery image" class="wp-image-$third"/></figure>
<!-- /wp:image --><figcaption class="blocks-gallery-caption wp-element-caption">Gallery caption</figcaption></figure>
<!-- /wp:gallery -->
HTML,
		'cover' => <<<HTML
<!-- wp:cover {"url":"$first_url","id":$first,"dimRatio":50,"focalPoint":{"x":0.25,"y":0.65}} -->
<div class="wp-block-cover"><span aria-hidden="true" class="wp-block-cover__background has-background-dim"></span><img class="wp-block-cover__image-background wp-image-$first" alt="" src="$first_url" style="object-position:25% 65%" data-object-fit="cover" data-object-position="25% 65%"/><div class="wp-block-cover__inner-container"><!-- wp:paragraph {"align":"center","placeholder":"Write title…"} -->
<p class="has-text-align-center">Cover title</p>
<!-- /wp:paragraph --></div></div>
<!-- /wp:cover -->
HTML,
		'media_text' => <<<HTML
<!-- wp:media-text {"mediaPosition":"right","mediaId":$second,"mediaLink":"$second_url","linkDestination":"media","mediaType":"image","mediaSizeSlug":"full","isStackedOnMobile":true} -->
<div class="wp-block-media-text has-media-on-the-right is-stacked-on-mobile"><div class="wp-block-media-text__content"><!-- wp:paragraph -->
<p>Media and text copy</p>
<!-- /wp:paragraph --></div><figure class="wp-block-media-text__media"><a href="$second_url"><img src="$second_url" alt="Media and text image" class="wp-image-$second size-full"/></a></figure></div>
<!-- /wp:media-text -->
HTML,
	);
}
