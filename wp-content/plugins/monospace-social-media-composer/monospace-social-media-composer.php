<?php
/**
 * Plugin Name: monospace ART - Social Media Composer
 * Update URI: false
 * Description: Write one post, check how it will look, and send it. Posts to Bluesky, a Facebook Page and Instagram (text, up to 4 pictures with alt text, a link, hashtags, a shorter text for Bluesky, written by hand or with a Shorten button). Nothing is ever posted by itself. Screens under Social.
 * Version: 0.5.1
 * Author: Hens Breet
 *
 * A feature plugin (ARCHITECTURE.md): depends only on monospace ART - Core; deactivated, it is gone from the whole site.
 * Plan: knowledge base, projects/social-media-composer/plan.md (Bluesky, Facebook, Instagram).
 *
 *   includes/class-bluesky.php   the Bluesky API and its text rules - no WordPress calls, testable on its own
 *   includes/class-facebook.php  the same for a Facebook Page
 *   includes/class-instagram.php the same for Instagram (Instagram API with Facebook Login: the Page's token)
 *   modules/instagram.php        the public picture copies Instagram fetches
 *   modules/platforms.php        which services there are and whether each is connected
 *   modules/secrets.php          the app password and Page token, encrypted (libsodium, key from the wp-config salts)
 *   modules/store.php            the private post type msmc_post: text, pictures, link, what was sent
 *   modules/image-prep.php       a JPEG copy of each picture under the service's size limit, without photo metadata
 *   modules/send.php             sending one post, once
 *   modules/rewrite.php          the Shorten for Bluesky button (the only AI call)
 *   modules/screen-composer.php  Social > New post and Social > Posts
 *   modules/screen-settings.php  Social > Connections
 */

if ( ! defined( 'ABSPATH' ) ) exit;
if ( ! function_exists( 'monospace_load_modules' ) ) return; // needs monospace ART - Core (wp-content/mu-plugins)

define( 'MSMC_DIR', __DIR__ );
define( 'MSMC_FILE', __FILE__ );
define( 'MSMC_VERSION', '0.5.1' );

require_once __DIR__ . '/includes/class-bluesky.php';
require_once __DIR__ . '/includes/class-facebook.php';
require_once __DIR__ . '/includes/class-instagram.php';

add_filter( 'monospace_feature_social-media-composer', '__return_true' );
add_action( 'init', function () { monospace_load_modules( __DIR__ . '/modules' ); } );
