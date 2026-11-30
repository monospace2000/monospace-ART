<?php
/** The services a post can go to. Each has its own sent state on the post (meta _msmc_<key>). */

if ( ! defined( 'ABSPATH' ) ) exit;

function msmc_platforms() {
    return [ 'bluesky' => 'Bluesky', 'facebook' => 'Facebook', 'instagram' => 'Instagram' ];
}

function msmc_ready( $platform ) {
    if ( $platform === 'instagram' ) return msmc_instagram_ready();
    return $platform === 'facebook' ? msmc_facebook_ready() : msmc_bluesky_ready();
}

function msmc_problems( $platform, $text, $link, array $images ) {
    if ( $platform === 'instagram' ) return MSMC_Instagram::problems( $text, $link, $images );
    return $platform === 'facebook' ? MSMC_Facebook::problems( $text, $link, $images ) : MSMC_Bluesky::problems( $text, $link, $images );
}

/** The text a service gets: Bluesky takes its own shorter one when there is one */
function msmc_text_for( $platform, array $post ) {
    return $platform === 'bluesky' && ( $post['bluesky_text'] ?? '' ) !== '' ? $post['bluesky_text'] : $post['text'];
}

/** "Bluesky, Facebook and Instagram" */
function msmc_names( array $platforms ) {
    $names = array_values( array_intersect_key( msmc_platforms(), array_flip( $platforms ) ) );
    $last  = (string) array_pop( $names );
    return $names ? implode( ', ', $names ) . ' and ' . $last : $last;
}
