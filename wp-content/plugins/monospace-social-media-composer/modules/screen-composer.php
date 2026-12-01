<?php
/**
 * Social > New post (compose, preview, Save draft or Post) and Social > Posts (the list).
 */

if ( ! defined( 'ABSPATH' ) ) exit;

add_action( 'admin_menu', function () {
    $new = add_menu_page( 'New social post', 'Social', 'manage_options', 'msmc', 'msmc_composer_screen', 'dashicons-share', '5.6' );
    add_submenu_page( 'msmc', 'New social post', 'New post', 'manage_options', 'msmc', 'msmc_composer_screen' );
    add_submenu_page( 'msmc', 'Social posts', 'Posts', 'manage_options', 'msmc-posts', 'msmc_list_screen' );
    add_action( 'load-' . $new, function () {
        add_action( 'admin_enqueue_scripts', 'msmc_composer_assets' );
    } );
} );

function msmc_composer_assets() {
    wp_enqueue_media();
    $url = plugins_url( 'assets/', MSMC_FILE );
    wp_enqueue_style( 'msmc-composer', $url . 'composer.css', [], filemtime( MSMC_DIR . '/assets/composer.css' ) );
    wp_enqueue_script( 'msmc-composer', $url . 'composer.js', [ 'jquery' ], filemtime( MSMC_DIR . '/assets/composer.js' ), true );
}

add_action( 'admin_post_msmc_compose', function () {
    if ( ! current_user_can( 'manage_options' ) ) wp_die( 'Not allowed.' );
    check_admin_referer( 'msmc_compose' );

    $id   = absint( $_POST['id'] ?? 0 );
    $text = trim( str_replace( "\r\n", "\n", wp_check_invalid_utf8( (string) wp_unslash( $_POST['text'] ?? '' ) ) ) );
    $short = trim( str_replace( "\r\n", "\n", wp_check_invalid_utf8( (string) wp_unslash( $_POST['bluesky_text'] ?? '' ) ) ) );
    $link = esc_url_raw( trim( (string) wp_unslash( $_POST['link'] ?? '' ) ), [ 'http', 'https' ] );

    $images = [];
    $alts   = (array) wp_unslash( $_POST['alt'] ?? [] );
    foreach ( array_values( (array) ( $_POST['image'] ?? [] ) ) as $i => $image_id ) {
        $image_id = absint( $image_id );
        if ( count( $images ) < MSMC_Bluesky::MAX_IMAGES && wp_attachment_is_image( $image_id ) ) {
            $images[] = [ 'id' => $image_id, 'alt' => sanitize_textarea_field( $alts[ $i ] ?? '' ) ];
        }
    }

    $user = get_current_user_id();
    $back = function ( $type, $message, $post_id, $page = 'msmc' ) use ( $user ) {
        set_transient( 'msmc_notice_' . $user, [ $type, $message ], 60 );
        wp_safe_redirect( add_query_arg( array_filter( [ 'page' => $page, 'post' => $post_id ] ), admin_url( 'admin.php' ) ) );
        exit;
    };

    if ( msmc_busy( $id ) ) $back( 'warning', 'This post is still being sent; nothing was changed.', $id );

    // Once a post has reached one service its content is fixed; it can still go to the others, as it is
    $old = $id ? msmc_get( $id ) : null;
    if ( $old && msmc_sent_to( $old ) ) {
        $saved = $id;
        list( $text, $link, $images, $short ) = [ $old['text'], $old['link'], $old['images'], $old['bluesky_text'] ];
    } else {
        $saved = msmc_save( $id, $text, $images, $link, $short );
        if ( is_wp_error( $saved ) ) $back( 'error', $saved->get_error_message(), $id );
    }

    if ( ( $_POST['do'] ?? '' ) !== 'send' ) $back( 'success', 'Draft saved. Nothing has been posted.', $saved );

    $to = array_values( array_diff( array_intersect( array_keys( msmc_platforms() ), (array) wp_unslash( $_POST['to'] ?? [] ) ), msmc_sent_to( msmc_get( $saved ) ) ) );
    if ( ! $to ) $back( 'error', 'Saved, not posted: no service was ticked.', $saved );

    // Everything is checked before anything is sent
    $problems = [];
    foreach ( $to as $platform ) $problems = array_merge( $problems, msmc_problems( $platform, msmc_text_for( $platform, [ 'text' => $text, 'bluesky_text' => $short ] ), $link, $images ) );
    if ( $problems ) $back( 'error', 'Saved as a draft, not posted. ' . implode( ' ', array_unique( $problems ) ), $saved );

    $done = $already = $failed = [];
    ignore_user_abort( true ); // leaving the page does not stop the send
    foreach ( array_values( $to ) as $i => $platform ) {
        msmc_queue_set( $saved, array_slice( $to, $i ) );
        $sent = msmc_send( $saved, $platform );
        if ( is_wp_error( $sent ) ) $failed[] = msmc_platforms()[ $platform ] . ': ' . $sent->get_error_message();
        elseif ( $sent === 'already' ) $already[] = $platform;
        else $done[] = $platform;
    }
    msmc_queue_set( $saved, [] );
    $message = $done ? 'Posted to ' . msmc_names( $done ) . '. ' : '';
    if ( $already ) $message .= 'An earlier attempt had already reached ' . msmc_names( $already ) . ', so nothing was posted there again. Changes made since that attempt are not in that post: check it there. ';
    if ( $failed ) $back( 'error', $message . 'Not posted - ' . implode( ' ', $failed ), $saved );
    $back( $already ? 'warning' : 'success', trim( $message ), 0, 'msmc-posts' );
} );

add_action( 'admin_post_msmc_trash', function () {
    if ( ! current_user_can( 'manage_options' ) ) wp_die( 'Not allowed.' );
    $id = absint( $_GET['post'] ?? 0 );
    check_admin_referer( 'msmc_trash_' . $id );
    if ( msmc_get( $id ) ) wp_trash_post( $id );
    set_transient( 'msmc_notice_' . get_current_user_id(), [ 'success', 'Removed from the list. Anything already posted stays where it is.' ], 60 );
    wp_safe_redirect( admin_url( 'admin.php?page=msmc-posts' ) );
    exit;
} );

/** [ label => full address ] of the owner's short links (the Short Links plugin, when it is on) */
function msmc_short_links() {
    if ( ! function_exists( 'monospace_short_links_all' ) ) return [];
    $out = [];
    foreach ( monospace_short_links_all() as $link ) {
        $url = monospace_short_links_public_url( $link['slug'] );
        $out[ MSMC_Bluesky::link_label( $url ) ] = $url;
    }
    return $out;
}

/** One picture row of the composer ('__ID__' etc. for the script's template) */
function msmc_image_row( $id, $thumb, $alt ) {
    ?>
    <li class="msmc-image">
        <input type="hidden" name="image[]" value="<?php echo esc_attr( $id ); ?>">
        <img src="<?php echo esc_url( $thumb ); ?>" alt="">
        <label>Alt text <textarea name="alt[]" rows="3" placeholder="What is in the picture, for people who can’t see it"><?php echo esc_textarea( $alt ); ?></textarea></label>
        <button type="button" class="button-link button-link-delete msmc-remove">Remove picture</button>
    </li>
    <?php
}

function msmc_composer_screen() {
    if ( ! current_user_can( 'manage_options' ) ) return;
    $id    = absint( $_GET['post'] ?? 0 );
    $post  = $id ? msmc_get( $id ) : null;
    $names = msmc_platforms();
    $post  = $post ?: [ 'id' => 0, 'text' => '', 'images' => [], 'link' => '', 'bluesky_text' => '' ] + array_fill_keys( array_keys( $names ), msmc_empty_state() );
    $sent  = msmc_sent_to( $post );
    $busy  = msmc_busy( $post['id'] ); // a Post that is still running
    $ready = array_values( array_filter( array_keys( $names ), 'msmc_ready' ) );
    $open  = array_values( array_diff( $ready, $sent ) ); // can still be posted to
    $bsky  = msmc_bluesky_account();
    $fb    = msmc_facebook_account();
    $ig    = msmc_instagram_account();
    $who   = [ 'instagram' => $ig['username'] !== '' ? $ig['username'] : 'your account', 'bluesky' => $bsky['handle'] !== '' ? '@' . $bsky['handle'] : 'your account', 'facebook' => $fb['page_name'] !== '' ? $fb['page_name'] : 'your Page' ];
    ?>
    <div class="wrap msmc">
        <h1><?php echo $post['id'] ? 'Social post' : 'New social post'; ?></h1>
        <?php msmc_notice(); ?>
        <?php if ( ! $ready ) : ?><div class="notice notice-info inline"><p>No service is connected yet, so you can write and save drafts but not post. <a href="<?php echo esc_url( admin_url( 'admin.php?page=msmc-connections' ) ); ?>">Connect one</a></p></div><?php endif; ?>
        <?php if ( $busy ) : ?>
            <div class="notice notice-info inline" id="msmc-sending" data-post="<?php echo (int) $post['id']; ?>" data-url="<?php echo esc_url( admin_url( 'admin.php?page=msmc&post=' . $post['id'] ) ); ?>" role="status"><p><span class="spinner is-active"></span> Still sending to <strong><?php echo esc_html( msmc_names( $busy ) ); ?></strong>… This page updates by itself; no need to press Post again.</p></div>
        <?php else : foreach ( $names as $key => $name ) if ( $post[ $key ]['state'] === 'sending' ) : ?>
            <div class="notice notice-warning inline"><p><?php echo esc_html( $name ); ?> was not confirmed. Check there; pressing Post now again does not post it twice.</p></div>
        <?php endif; endif; ?>
        <?php if ( $sent ) : ?>
            <div class="notice notice-success inline"><p>This post <?php echo $busy ? 'is being' : 'was'; ?> sent and can’t be changed.
                <?php foreach ( $sent as $key ) printf( ' <a href="%s" target="_blank" rel="noopener">See it on %s</a>', esc_url( $post[ $key ]['url'] ), esc_html( $names[ $key ] ) ); ?></p></div>
        <?php endif; ?>
        <?php foreach ( $names as $key => $name ) if ( $post[ $key ]['state'] === 'failed' ) : ?>
            <div class="notice notice-error inline"><p>The last attempt on <?php echo esc_html( $name ); ?> failed: <?php echo esc_html( $post[ $key ]['error'] ); ?></p></div>
        <?php endif; ?>

        <form id="msmc-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-max="<?php echo (int) MSMC_Bluesky::MAX_GRAPHEMES; ?>" data-images="<?php echo (int) MSMC_Bluesky::MAX_IMAGES; ?>" data-sent="<?php echo $sent ? '1' : '0'; ?>">
            <input type="hidden" name="action" value="msmc_compose">
            <input type="hidden" name="id" value="<?php echo (int) $post['id']; ?>">
            <?php wp_nonce_field( 'msmc_compose' ); ?>
            <fieldset class="msmc-cols" <?php disabled( $sent || $busy ); ?>>
                <div class="msmc-write">
                    <p><label for="msmc-text"><strong>Text</strong></label>
                    <textarea id="msmc-text" name="text" rows="7" placeholder="What do you want to say? Hashtags and addresses become links."><?php echo esc_textarea( $post['text'] ); ?></textarea></p>

                    <p class="msmc-short-text" <?php if ( $post['bluesky_text'] === '' ) echo 'hidden'; ?>><label for="msmc-bsky"><strong>Shorter text for Bluesky</strong> (<span class="msmc-bsky-count"></span>)</label>
                    <textarea id="msmc-bsky" name="bluesky_text" rows="4" placeholder="Bluesky takes <?php echo (int) MSMC_Bluesky::MAX_GRAPHEMES; ?> characters, the link included. Only Bluesky gets this; leave it empty to use the text above."><?php echo esc_textarea( $post['bluesky_text'] ); ?></textarea>
                    <?php if ( msmc_rewrite_available() ) : ?>
                    <span class="msmc-rewrite"><button type="button" class="button" id="msmc-shorten">Shorten for Bluesky</button>
                        <span class="msmc-rewriting" hidden><span class="spinner is-active"></span> Rewriting…</span>
                        <span class="msmc-rewrite-note description" aria-live="polite">Claude writes a shorter version here; check it before posting. Costs well under a cent.</span></span>
                    <?php endif; ?></p>

                    <p><label for="msmc-link"><strong>Link</strong> (optional)</label>
                    <input type="url" id="msmc-link" name="link" value="<?php echo esc_attr( $post['link'] ); ?>" placeholder="https://" list="msmc-short" autocapitalize="none">
                    <datalist id="msmc-short"><?php foreach ( msmc_short_links() as $label => $url ) printf( '<option value="%s">%s</option>', esc_attr( $url ), esc_html( $label ) ); ?></datalist></p>

                    <p><strong>Pictures</strong> (up to <?php echo (int) MSMC_Bluesky::MAX_IMAGES; ?>)</p>
                    <ul id="msmc-images">
                        <?php foreach ( $post['images'] as $image ) msmc_image_row( (int) $image['id'], (string) wp_get_attachment_image_url( $image['id'], 'medium' ), (string) $image['alt'] ); ?>
                    </ul>
                    <p><button type="button" class="button" id="msmc-add">Add pictures</button></p>
                    <template id="msmc-image-row"><?php msmc_image_row( '', '', '' ); ?></template>
                </div>

                <div class="msmc-side">
                    <?php foreach ( $names as $key => $name ) : ?>
                    <div class="msmc-block" data-platform="<?php echo esc_attr( $key ); ?>">
                        <p><strong>Preview: <?php echo esc_html( $name ); ?></strong></p>
                        <div class="msmc-preview" aria-live="polite">
                            <div class="msmc-who"><?php echo esc_html( $who[ $key ] ); ?></div>
                            <?php if ( $key === 'instagram' ) : // pictures first, then the caption ?>
                            <div class="msmc-frames"></div>
                            <div class="msmc-preview-text"></div>
                            <?php else : ?>
                            <div class="msmc-preview-text"></div>
                            <div class="msmc-preview-images"></div>
                            <?php endif; ?>
                        </div>
                        <?php if ( $key === 'instagram' ) : ?><p class="msmc-note description" hidden></p><?php endif; ?>
                        <?php if ( $key === 'bluesky' ) : ?><p class="msmc-count"></p><?php endif; ?>
                    </div>
                    <?php endforeach; ?>
                    <ul class="msmc-problems"></ul>
                </div>
            </fieldset>

            <?php if ( ! $busy && ( ! $sent || $open ) ) : ?>
            <p class="msmc-to"><strong>Post to</strong>
                <?php foreach ( $names as $key => $name ) :
                    if ( in_array( $key, $sent, true ) ) continue; ?>
                    <label><input type="checkbox" name="to[]" value="<?php echo esc_attr( $key ); ?>" data-name="<?php echo esc_attr( $name ); ?>" <?php checked( in_array( $key, $open, true ) && ! $sent ); disabled( ! in_array( $key, $open, true ) ); ?>>
                        <?php echo esc_html( $name ); ?><?php if ( ! in_array( $key, $ready, true ) ) echo ' (not connected)'; ?></label>
                <?php endforeach; ?>
            </p>
            <p class="msmc-actions">
                <button type="submit" class="button button-primary" name="do" value="send" <?php disabled( ! $open ); ?> data-ready="<?php echo $open ? '1' : '0'; ?>">Post now</button>
                <?php if ( ! $sent ) : ?><button type="submit" class="button" name="do" value="draft">Save draft</button><?php endif; ?>
                <span class="msmc-busy" hidden><span class="spinner is-active"></span> <span></span></span>
            </p>
            <?php endif; ?>
        </form>
    </div>
    <?php
}

function msmc_list_screen() {
    if ( ! current_user_can( 'manage_options' ) ) return;
    $page  = max( 1, absint( $_GET['paged'] ?? 1 ) );
    $query = new WP_Query( [ 'post_type' => 'msmc_post', 'post_status' => 'private', 'posts_per_page' => 30, 'paged' => $page, 'orderby' => 'modified' ] );
    ?>
    <div class="wrap msmc">
        <h1 class="wp-heading-inline">Social posts</h1>
        <a class="page-title-action" href="<?php echo esc_url( admin_url( 'admin.php?page=msmc' ) ); ?>">New post</a>
        <hr class="wp-header-end">
        <?php msmc_notice(); ?>
        <?php if ( ! $query->posts ) : ?><p>No posts yet.</p><?php else : ?>
        <table class="widefat striped">
            <thead><tr><th>Post</th><?php foreach ( msmc_platforms() as $name ) echo '<th>' . esc_html( $name ) . '</th>'; ?></tr></thead>
            <tbody>
            <?php foreach ( $query->posts as $p ) :
                $post  = msmc_get( $p->ID );
                $busy  = msmc_busy( $p->ID );
                $edit  = admin_url( 'admin.php?page=msmc&post=' . $p->ID );
                $trash = wp_nonce_url( admin_url( 'admin-post.php?action=msmc_trash&post=' . $p->ID ), 'msmc_trash_' . $p->ID );
                ?>
                <tr>
                    <td>
                        <strong><a href="<?php echo esc_url( $edit ); ?>"><?php echo esc_html( $p->post_title ); ?></a></strong>
                        <div class="row-actions visible">
                            <a href="<?php echo esc_url( $edit ); ?>"><?php echo msmc_sent_to( $post ) ? 'View' : 'Edit'; ?></a> |
                            <a class="submitdelete" style="color:#b32d2e" href="<?php echo esc_url( $trash ); ?>">Remove from list</a>
                        </div>
                    </td>
                    <?php foreach ( msmc_platforms() as $key => $name ) : $s = $post[ $key ]; ?>
                    <td>
                        <?php if ( $s['state'] !== 'sent' && in_array( $key, $busy, true ) ) : ?>
                            Still sending… reload to see
                        <?php elseif ( $s['state'] === 'sent' ) : ?>
                            <a href="<?php echo esc_url( $s['url'] ); ?>" target="_blank" rel="noopener">Sent</a><br><?php echo esc_html( mysql2date( 'M j, Y g:i a', $s['time'] ) ); ?>
                        <?php elseif ( $s['state'] === 'failed' ) : ?>
                            <span style="color:#b32d2e">Failed</span><br><?php echo esc_html( $s['error'] ); ?>
                        <?php elseif ( $s['state'] === 'sending' ) : ?>
                            Not confirmed - open it and press Post now again (it will not post twice)
                        <?php else : ?>
                            <?php echo msmc_sent_to( $post ) ? 'Not sent' : 'Draft'; ?>
                        <?php endif; ?>
                    </td>
                    <?php endforeach; ?>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php echo '<p>' . wp_kses_post( (string) paginate_links( [ 'base' => add_query_arg( 'paged', '%#%' ), 'format' => '', 'current' => $page, 'total' => $query->max_num_pages ] ) ) . '</p>'; ?>
        <?php endif; ?>
    </div>
    <?php
}
