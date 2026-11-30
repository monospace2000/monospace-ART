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

    $saved = msmc_save( $id, $text, $images, $link );
    if ( is_wp_error( $saved ) ) $back( 'error', $saved->get_error_message(), $id );

    if ( ( $_POST['do'] ?? '' ) !== 'send' ) $back( 'success', 'Draft saved. Nothing has been posted.', $saved );

    $problems = MSMC_Bluesky::problems( $text, $link, $images );
    if ( $problems ) $back( 'error', 'Saved as a draft, not posted. ' . implode( ' ', $problems ), $saved );

    $sent = msmc_send_bluesky( $saved );
    if ( is_wp_error( $sent ) ) $back( 'error', 'Not posted. ' . $sent->get_error_message(), $saved );
    if ( $sent === 'already' ) $back( 'warning', 'An earlier attempt had already reached Bluesky, so nothing was posted again. Changes made since that attempt are not in the post: check it there.', 0, 'msmc-posts' );
    $back( 'success', 'Posted to Bluesky.', 0, 'msmc-posts' );
} );

add_action( 'admin_post_msmc_trash', function () {
    if ( ! current_user_can( 'manage_options' ) ) wp_die( 'Not allowed.' );
    $id = absint( $_GET['post'] ?? 0 );
    check_admin_referer( 'msmc_trash_' . $id );
    if ( msmc_get( $id ) ) wp_trash_post( $id );
    set_transient( 'msmc_notice_' . get_current_user_id(), [ 'success', 'Removed from the list. Anything already on Bluesky stays there.' ], 60 );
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
    $post  = $post ?: [ 'id' => 0, 'text' => '', 'images' => [], 'link' => '', 'bluesky' => [ 'state' => '', 'url' => '', 'error' => '' ] ];
    $sent  = $post['bluesky']['state'] === 'sent';
    $ready = msmc_bluesky_ready();
    $a     = msmc_bluesky_account();
    ?>
    <div class="wrap msmc">
        <h1><?php echo $post['id'] ? 'Social post' : 'New social post'; ?></h1>
        <?php msmc_notice(); ?>
        <?php if ( ! $ready ) : ?><div class="notice notice-info inline"><p>Bluesky is not connected yet, so you can write and save drafts but not post. <a href="<?php echo esc_url( admin_url( 'admin.php?page=msmc-connections' ) ); ?>">Connect Bluesky</a></p></div><?php endif; ?>
        <?php if ( $sent ) : ?>
            <div class="notice notice-success inline"><p>This post was sent and can’t be changed. <a href="<?php echo esc_url( $post['bluesky']['url'] ); ?>" target="_blank" rel="noopener">See it on Bluesky</a></p></div>
        <?php elseif ( $post['bluesky']['state'] === 'failed' ) : ?>
            <div class="notice notice-error inline"><p>The last attempt failed: <?php echo esc_html( $post['bluesky']['error'] ); ?></p></div>
        <?php endif; ?>

        <form id="msmc-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-max="<?php echo (int) MSMC_Bluesky::MAX_GRAPHEMES; ?>" data-images="<?php echo (int) MSMC_Bluesky::MAX_IMAGES; ?>">
            <input type="hidden" name="action" value="msmc_compose">
            <input type="hidden" name="id" value="<?php echo (int) $post['id']; ?>">
            <?php wp_nonce_field( 'msmc_compose' ); ?>
            <fieldset class="msmc-cols" <?php disabled( $sent ); ?>>
                <div class="msmc-write">
                    <p><label for="msmc-text"><strong>Text</strong></label>
                    <textarea id="msmc-text" name="text" rows="7" placeholder="What do you want to say? Hashtags and addresses become links."><?php echo esc_textarea( $post['text'] ); ?></textarea></p>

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
                    <p><strong>Preview: Bluesky</strong></p>
                    <div class="msmc-preview" aria-live="polite">
                        <div class="msmc-who"><?php echo esc_html( $a['handle'] !== '' ? '@' . $a['handle'] : 'your account' ); ?></div>
                        <div class="msmc-preview-text"></div>
                        <div class="msmc-preview-images"></div>
                    </div>
                    <p class="msmc-count"></p>
                    <ul class="msmc-problems"></ul>
                </div>
            </fieldset>

            <?php if ( ! $sent ) : ?>
            <p class="msmc-actions">
                <button type="submit" class="button button-primary" name="do" value="send" <?php disabled( ! $ready ); ?> data-ready="<?php echo $ready ? '1' : '0'; ?>">Post to Bluesky</button>
                <button type="submit" class="button" name="do" value="draft">Save draft</button>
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
            <thead><tr><th>Post</th><th>Bluesky</th></tr></thead>
            <tbody>
            <?php foreach ( $query->posts as $p ) :
                $post  = msmc_get( $p->ID );
                $b     = $post['bluesky'];
                $edit  = admin_url( 'admin.php?page=msmc&post=' . $p->ID );
                $trash = wp_nonce_url( admin_url( 'admin-post.php?action=msmc_trash&post=' . $p->ID ), 'msmc_trash_' . $p->ID );
                ?>
                <tr>
                    <td>
                        <strong><a href="<?php echo esc_url( $edit ); ?>"><?php echo esc_html( $p->post_title ); ?></a></strong>
                        <div class="row-actions visible">
                            <a href="<?php echo esc_url( $edit ); ?>"><?php echo $b['state'] === 'sent' ? 'View' : 'Edit'; ?></a> |
                            <a class="submitdelete" style="color:#b32d2e" href="<?php echo esc_url( $trash ); ?>">Remove from list</a>
                        </div>
                    </td>
                    <td>
                        <?php if ( $b['state'] === 'sent' ) : ?>
                            <a href="<?php echo esc_url( $b['url'] ); ?>" target="_blank" rel="noopener">Sent</a><br><?php echo esc_html( mysql2date( 'M j, Y g:i a', $b['time'] ) ); ?>
                        <?php elseif ( $b['state'] === 'failed' ) : ?>
                            <span style="color:#b32d2e">Failed</span><br><?php echo esc_html( $b['error'] ); ?>
                        <?php elseif ( $b['state'] === 'sending' ) : ?>
                            Not confirmed - open it and press Post again (it will not post twice)
                        <?php else : ?>
                            Draft
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php echo '<p>' . wp_kses_post( (string) paginate_links( [ 'base' => add_query_arg( 'paged', '%#%' ), 'format' => '', 'current' => $page, 'total' => $query->max_num_pages ] ) ) . '</p>'; ?>
        <?php endif; ?>
    </div>
    <?php
}
