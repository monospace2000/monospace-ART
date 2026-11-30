<?php
/**
 * Plugin Name: monospace ART - Social Media Composer
 * Update URI: false
 * Description: Write one post, check how it will look, and send it. Version 0.1 posts to Bluesky (text, up to 4 pictures with alt text, a link, hashtags). Nothing is ever posted by itself. Screens under Social.
 * Version: 0.1.0
 * Author: Hens Breet
 *
 * A feature plugin (ARCHITECTURE.md): depends only on monospace ART - Core; deactivated, it is gone from the whole site.
 * Plan: knowledge base, projects/social-media-composer/plan.md (Phases 1 and 2 built, Bluesky only).
 *
 *   includes/class-bluesky.php   the Bluesky API and its text rules - no WordPress calls, testable on its own
 *   modules/secrets.php          the app password, encrypted (libsodium, key from the wp-config salts)
 *   modules/store.php            the private post type msmc_post: text, pictures, link, what was sent
 *   modules/image-prep.php       a JPEG copy of each picture under Bluesky's size limit, without photo metadata
 *   modules/send.php             sending one post, once
 *   modules/screen-composer.php  Social > New post and Social > Posts
 *   modules/screen-settings.php  Social > Connections
 */

if ( ! defined( 'ABSPATH' ) ) exit;
if ( ! function_exists( 'monospace_load_modules' ) ) return; // needs monospace ART - Core (wp-content/mu-plugins)

define( 'MSMC_DIR', __DIR__ );
define( 'MSMC_FILE', __FILE__ );
define( 'MSMC_VERSION', '0.1.0' );

require_once __DIR__ . '/includes/class-bluesky.php';

add_filter( 'monospace_feature_social-media-composer', '__return_true' );
add_action( 'init', function () { monospace_load_modules( __DIR__ . '/modules' ); } );
