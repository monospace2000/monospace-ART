<?php
/**
 * Sending one post to Bluesky, once. Only ever started by the owner pressing Post.
 * A lock stops two sends running together; the record key is stored before sending, so an attempt that timed out but
 * did arrive is found again instead of posted twice - the owner is told, since edits made after that attempt are not in it.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

/** True, 'already' (an earlier attempt had arrived), or a WP_Error in plain words */
function msmc_send_bluesky( $id ) {
    $post = msmc_get( $id );
    if ( ! $post ) return new WP_Error( 'msmc', 'That post no longer exists.' );
    $state = $post['bluesky'];
    if ( $state['state'] === 'sent' ) return new WP_Error( 'msmc', 'That post was already sent.' );
    if ( ! msmc_bluesky_ready() ) return new WP_Error( 'msmc', 'Bluesky is not set up yet (Social → Connections).' );

    // add_option() fails when the lock exists; a lock older than 5 minutes belongs to a request that died
    $lock = 'msmc_lock_' . (int) $id;
    if ( (int) get_option( $lock ) < time() - 300 ) delete_option( $lock );
    if ( ! add_option( $lock, time(), '', false ) ) return new WP_Error( 'msmc', 'This post is being sent right now.' );

    try {
        $images = [];
        foreach ( $post['images'] as $image ) {
            $jpeg = msmc_image_jpeg( (int) $image['id'] );
            if ( is_wp_error( $jpeg ) ) throw new RuntimeException( $jpeg->get_error_message() );
            $images[] = $jpeg + [ 'alt' => (string) ( $image['alt'] ?? '' ) ];
        }

        if ( $state['rkey'] === '' ) $state['rkey'] = MSMC_Bluesky::new_rkey();
        $state['state']    = 'sending';
        $state['error']    = '';
        $state['attempts'] = (int) $state['attempts'] + 1;
        $state['time']     = current_time( 'mysql' );
        msmc_set_state( $id, $state );

        $sent = msmc_bluesky_client()->publish( $post['text'], $post['link'], $images, $state['rkey'] );

        msmc_set_state( $id, array_merge( $state, [ 'state' => 'sent', 'uri' => $sent['uri'], 'url' => $sent['url'], 'time' => current_time( 'mysql' ) ] ) );
        $result = empty( $sent['already'] ) ? true : 'already';
    } catch ( Throwable $e ) {
        msmc_set_state( $id, array_merge( $state, [ 'state' => 'failed', 'error' => $e->getMessage(), 'time' => current_time( 'mysql' ) ] ) );
        $result = new WP_Error( 'msmc', $e->getMessage() );
    }
    delete_option( $lock );
    return $result;
}
