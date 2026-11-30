<?php
/** The services a post can go to. Each has its own sent state on the post (meta _msmc_<key>). */

if ( ! defined( 'ABSPATH' ) ) exit;

function msmc_platforms() {
    return [ 'bluesky' => 'Bluesky', 'facebook' => 'Facebook' ];
}

function msmc_ready( $platform ) {
    return $platform === 'facebook' ? msmc_facebook_ready() : msmc_bluesky_ready();
}

function msmc_problems( $platform, $text, $link, array $images ) {
    return $platform === 'facebook' ? MSMC_Facebook::problems( $text, $link, $images ) : MSMC_Bluesky::problems( $text, $link, $images );
}

/** "Bluesky and Facebook" */
function msmc_names( array $platforms ) {
    return implode( ' and ', array_intersect_key( msmc_platforms(), array_flip( $platforms ) ) );
}
