<?php
/**
 * The posts: private post type msmc_post (no public address, no editor of its own).
 *   post_content   the text
 *   _msmc_images   [ [ 'id' => attachment, 'alt' => text for this post ], ... ]
 *   _msmc_link     full address or ''
 *   _msmc_bluesky_text  a shorter text for Bluesky only, '' = the same text as everywhere
 *   _msmc_bluesky  [ 'state' => ''|'sending'|'sent'|'failed', 'rkey', 'uri', 'url', 'error', 'attempts', 'time' ]
 *   _msmc_facebook the same, with 'message' and 'first' (what an earlier attempt sent, and when) instead of 'rkey'
 *   _msmc_instagram the same; 'rkey' holds the container id stored just before publishing, 'first' when
 */

if ( ! defined( 'ABSPATH' ) ) exit;

register_post_type( 'msmc_post', [
    'label'               => 'Social posts',
    'public'              => false,
    'show_ui'             => false,
    'show_in_rest'        => false,
    'exclude_from_search' => true,
    'can_export'          => false,
    'rewrite'             => false,
    'supports'            => [ 'title', 'editor' ],
] );

function msmc_get( $id ) {
    $p = get_post( (int) $id );
    if ( ! $p || $p->post_type !== 'msmc_post' || $p->post_status === 'trash' ) return null;
    $post = [
        'id'      => $p->ID,
        'text'    => (string) $p->post_content,
        'images'  => array_values( array_filter( (array) get_post_meta( $p->ID, '_msmc_images', true ), function ( $i ) { return ! empty( $i['id'] ); } ) ),
        'link'    => (string) get_post_meta( $p->ID, '_msmc_link', true ),
        'bluesky_text' => (string) get_post_meta( $p->ID, '_msmc_bluesky_text', true ),
        'date'    => $p->post_date,
    ];
    foreach ( array_keys( msmc_platforms() ) as $key ) {
        $post[ $key ] = array_merge( msmc_empty_state(), array_filter( (array) get_post_meta( $p->ID, '_msmc_' . $key, true ) ) );
    }
    return $post;
}

function msmc_empty_state() {
    return [ 'state' => '', 'rkey' => '', 'message' => '', 'first' => 0, 'uri' => '', 'url' => '', 'error' => '', 'attempts' => 0, 'time' => '' ];
}

/** The services a post has reached */
function msmc_sent_to( array $post ) {
    return array_values( array_filter( array_keys( msmc_platforms() ), function ( $key ) use ( $post ) { return ( $post[ $key ]['state'] ?? '' ) === 'sent'; } ) );
}

/** Creates ($id 0) or updates a post; returns its id or a WP_Error. A sent post is never changed. */
function msmc_save( $id, $text, array $images, $link, $bluesky_text = '' ) {
    $old = $id ? msmc_get( $id ) : null;
    if ( $id && ! $old ) return new WP_Error( 'msmc', 'That post no longer exists.' );
    if ( $old && msmc_sent_to( $old ) ) return new WP_Error( 'msmc', 'That post was already sent and can’t be changed.' );

    // wp_insert_post() expects slashed data and runs content filters; the text is stored as typed
    $title = wp_trim_words( $text, 10, '…' );
    $data  = [ 'post_type' => 'msmc_post', 'post_status' => 'private', 'post_title' => wp_slash( $title !== '' ? $title : '(pictures only)' ), 'post_content' => wp_slash( $text ) ];
    if ( $id ) $data['ID'] = $id;

    $kses = has_filter( 'content_save_pre', 'wp_filter_post_kses' );
    if ( $kses ) kses_remove_filters();
    $new = wp_insert_post( $data, true );
    if ( $kses ) kses_init_filters();
    if ( is_wp_error( $new ) ) return $new;

    update_post_meta( $new, '_msmc_images', wp_slash( $images ) );
    update_post_meta( $new, '_msmc_link', wp_slash( $link ) );
    update_post_meta( $new, '_msmc_bluesky_text', wp_slash( $bluesky_text ) );
    return $new;
}

function msmc_set_state( $id, $platform, array $state ) {
    update_post_meta( $id, '_msmc_' . $platform, wp_slash( $state ) );
}
