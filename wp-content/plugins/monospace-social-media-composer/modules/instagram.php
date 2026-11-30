<?php
/**
 * What Instagram needs from the site:
 *   - a public address for each picture: a framed copy under uploads/msmc-temp/ with an unguessable name, deleted as
 *     soon as the send ends (leftovers of a request that died are swept after an hour);
 */

if ( ! defined( 'ABSPATH' ) ) exit;

/** [ dir, url ] of the folder for the temporary copies, swept of anything old */
function msmc_temp_folder() {
    $up  = wp_upload_dir( null, false );
    $dir = trailingslashit( $up['basedir'] ) . 'msmc-temp';
    if ( ! wp_mkdir_p( $dir ) ) throw new RuntimeException( 'Could not make a folder for the picture copies.' );
    if ( ! file_exists( $dir . '/index.html' ) ) file_put_contents( $dir . '/index.html', '' );
    foreach ( (array) glob( $dir . '/*.jpg' ) as $old ) if ( filemtime( $old ) < time() - HOUR_IN_SECONDS ) wp_delete_file( $old );
    return [ $dir, set_url_scheme( trailingslashit( $up['baseurl'] ) . 'msmc-temp', 'https' ) ];
}

/** Sends a saved post to Instagram; $before_publish stores the container id */
function msmc_instagram_publish( array $post, callable $before_publish ) {
    if ( function_exists( 'set_time_limit' ) ) @set_time_limit( 300 );
    $files  = [];
    $images = [];
    $ratio  = 0;
    try {
        list( $dir, $url ) = $post['images'] ? msmc_temp_folder() : [ '', '' ];
        foreach ( $post['images'] as $image ) {
            // One shape for the whole post: the first picture's (Instagram would crop the others to it)
            if ( ! $ratio ) {
                $first = msmc_image_open( (int) $image['id'] );
                if ( is_wp_error( $first ) ) throw new RuntimeException( $first->get_error_message() );
                $ratio = MSMC_Instagram::ratio( imagesx( $first ), imagesy( $first ) );
                unset( $first );
            }
            $jpeg = msmc_image_framed( (int) $image['id'], $ratio );
            if ( is_wp_error( $jpeg ) ) throw new RuntimeException( $jpeg->get_error_message() );
            $name = bin2hex( random_bytes( 16 ) ) . '.jpg';
            if ( file_put_contents( "$dir/$name", $jpeg['bytes'] ) === false ) throw new RuntimeException( 'Could not write a picture copy.' );
            $files[]  = "$dir/$name";
            $images[] = [ 'url' => "$url/$name", 'alt' => (string) ( $image['alt'] ?? '' ) ];
        }
        return msmc_instagram_client()->publish( $post['text'], $post['link'], $images, $before_publish, msmc_instagram_account()['username'] );
    } finally {
        foreach ( $files as $file ) wp_delete_file( $file );
    }
}

// The 60-day token renewal of version 0.3 is gone (the Page token does not expire): clear a leftover event
add_action( 'init', function () {
    if ( wp_next_scheduled( 'msmc_instagram_renew' ) ) wp_clear_scheduled_hook( 'msmc_instagram_renew' );
}, 20 );
