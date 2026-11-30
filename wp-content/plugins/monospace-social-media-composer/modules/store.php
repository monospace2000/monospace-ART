<?php
/**
 * The posts: private post type msmc_post (no public address, no editor of its own).
 *   post_content   the text
 *   _msmc_images   [ [ 'id' => attachment, 'alt' => text for this post ], ... ]
 *   _msmc_link     full address or ''
 *   _msmc_bluesky  [ 'state' => ''|'sending'|'sent'|'failed', 'rkey', 'uri', 'url', 'error', 'attempts', 'time' ]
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
    $state = (array) get_post_meta( $p->ID, '_msmc_bluesky', true );
    return [
        'id'      => $p->ID,
        'text'    => (string) $p->post_content,
        'images'  => array_values( array_filter( (array) get_post_meta( $p->ID, '_msmc_images', true ), function ( $i ) { return ! empty( $i['id'] ); } ) ),
        'link'    => (string) get_post_meta( $p->ID, '_msmc_link', true ),
        'bluesky' => array_merge( [ 'state' => '', 'rkey' => '', 'uri' => '', 'url' => '', 'error' => '', 'attempts' => 0, 'time' => '' ], $state ),
        'date'    => $p->post_date,
    ];
}

/** Creates ($id 0) or updates a post; returns its id or a WP_Error. A sent post is never changed. */
function msmc_save( $id, $text, array $images, $link ) {
    $old = $id ? msmc_get( $id ) : null;
    if ( $id && ! $old ) return new WP_Error( 'msmc', 'That post no longer exists.' );
    if ( $old && $old['bluesky']['state'] === 'sent' ) return new WP_Error( 'msmc', 'That post was already sent and can’t be changed.' );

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
    return $new;
}

function msmc_set_state( $id, array $state ) {
    update_post_meta( $id, '_msmc_bluesky', wp_slash( $state ) );
}
