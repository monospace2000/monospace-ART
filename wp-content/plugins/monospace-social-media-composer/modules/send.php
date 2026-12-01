<?php
/**
 * Sending one post to one service, once. Only ever started by the owner pressing Post.
 * A lock stops two sends running together. Before a second attempt the service is asked whether the first one arrived
 * (Bluesky: the record key stored before sending; Facebook: a recent post with the same text; Instagram: the status of the
 * container stored just before publishing), so a request that timed
 * out is not posted twice - the owner is told, since edits made after that attempt are not in it.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

/** True, 'already' (an earlier attempt had arrived), or a WP_Error in plain words */
function msmc_send( $id, $platform ) {
    $post = msmc_get( $id );
    if ( ! $post ) return new WP_Error( 'msmc', 'That post no longer exists.' );
    $name  = msmc_platforms()[ $platform ];
    $state = $post[ $platform ];
    if ( $state['state'] === 'sent' ) return new WP_Error( 'msmc', 'That post was already sent to ' . $name . '.' );
    if ( ! msmc_ready( $platform ) ) return new WP_Error( 'msmc', $name . ' is not set up yet (Social → Connections).' );

    // add_option() fails when the lock exists; a lock older than 5 minutes belongs to a request that died
    $lock = 'msmc_lock_' . (int) $id . '_' . $platform;
    if ( (int) get_option( $lock ) < time() - 300 ) delete_option( $lock );
    if ( ! add_option( $lock, time(), '', false ) ) return new WP_Error( 'msmc', 'This post is being sent right now.' );

    try {
        // Instagram: its own copies and its own way of recognizing an earlier attempt (modules/instagram.php)
        $max    = $platform === 'facebook' ? MSMC_Facebook::MAX_BLOB : MSMC_Bluesky::MAX_BLOB;
        $images = [];
        foreach ( $platform === 'instagram' ? [] : $post['images'] as $image ) {
            $jpeg = msmc_image_jpeg( (int) $image['id'], 2000, $max );
            if ( is_wp_error( $jpeg ) ) throw new RuntimeException( $jpeg->get_error_message() );
            $images[] = $jpeg + [ 'alt' => (string) ( $image['alt'] ?? '' ) ];
        }

        $sent = null;
        if ( $platform === 'facebook' ) {
            if ( $state['first'] && ( $sent = msmc_facebook_client()->find( $state['message'], (int) $state['first'] ) ) ) $sent['already'] = true;
            if ( ! $sent ) {
                $state['message'] = MSMC_Facebook::message( $post['text'], $post['link'], (bool) $images );
                // A post without text can't be recognized later, so it is never taken for an earlier one
                $state['first'] = $state['message'] === '' ? 0 : ( $state['first'] ?: time() );
            }
        } elseif ( $platform === 'instagram' ) {
            if ( $state['rkey'] !== '' && ( $sent = msmc_instagram_client()->find( $state['rkey'], (int) $state['first'], msmc_instagram_account()['username'] ) ) ) $sent['already'] = true;
        } elseif ( $state['rkey'] === '' ) {
            $state['rkey'] = MSMC_Bluesky::new_rkey();
        }
        $state['state']    = 'sending';
        $state['error']    = '';
        $state['attempts'] = (int) $state['attempts'] + 1;
        $state['time']     = current_time( 'mysql' );
        msmc_set_state( $id, $platform, $state );

        if ( ! $sent && $platform === 'instagram' ) {
            $sent = msmc_instagram_publish( $post, function ( $container ) use ( $id, &$state ) {
                $state['rkey']  = $container;
                $state['first'] = time();
                msmc_set_state( $id, 'instagram', $state );
            } );
        } elseif ( ! $sent ) {
            $sent = $platform === 'facebook'
                ? msmc_facebook_client()->publish( $post['text'], $post['link'], $images )
                : msmc_bluesky_client()->publish( msmc_text_for( 'bluesky', $post ), $post['link'], $images, $state['rkey'] );
        }

        msmc_set_state( $id, $platform, array_merge( $state, [ 'state' => 'sent', 'uri' => $sent['uri'], 'url' => $sent['url'], 'time' => current_time( 'mysql' ) ] ) );
        $result = empty( $sent['already'] ) ? true : 'already';
    } catch ( Throwable $e ) {
        msmc_set_state( $id, $platform, array_merge( $state, [ 'state' => 'failed', 'error' => $e->getMessage(), 'time' => current_time( 'mysql' ) ] ) );
        $result = new WP_Error( 'msmc', $e->getMessage() );
    }
    delete_option( $lock );
    return $result;
}

/*
 * The services a running Post still has to finish (the one being sent and those waiting their turn), so a composer or
 * Posts screen opened meanwhile can say so. A request that died leaves it behind: ignored after six minutes.
 */
function msmc_queue_set( $id, array $platforms ) {
    $name = 'msmc_queue_' . (int) $id;
    if ( ! $platforms ) delete_option( $name );
    else update_option( $name, [ 'at' => time(), 'to' => array_values( $platforms ) ], false );
}

function msmc_busy( $id ) {
    $q = $id ? get_option( 'msmc_queue_' . (int) $id ) : false;
    return is_array( $q ) && (int) ( $q['at'] ?? 0 ) > time() - 360 ? (array) $q['to'] : [];
}

add_action( 'wp_ajax_msmc_busy', function () {
    if ( ! current_user_can( 'manage_options' ) ) wp_send_json_error( 'Not allowed.', 403 );
    check_ajax_referer( 'msmc_compose' );
    wp_send_json_success( msmc_names( msmc_busy( absint( $_GET['post'] ?? 0 ) ) ) );
} );
