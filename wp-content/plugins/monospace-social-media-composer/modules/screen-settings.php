<?php
/**
 * Social > Connections: the Bluesky handle and app password, with a sign-in test. Admin UI style (CLAUDE.md):
 * WP-native parts, a folding panel that starts closed with a state chip.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

add_action( 'admin_menu', function () {
    add_submenu_page( 'msmc', 'Connections', 'Connections', 'manage_options', 'msmc-connections', 'msmc_settings_screen' );
}, 20 );

add_action( 'admin_post_msmc_settings', function () {
    if ( ! current_user_can( 'manage_options' ) ) wp_die( 'Not allowed.' );
    check_admin_referer( 'msmc_settings' );

    $handle   = strtolower( ltrim( trim( sanitize_text_field( wp_unslash( $_POST['handle'] ?? '' ) ) ), '@' ) );
    $password = trim( (string) wp_unslash( $_POST['password'] ?? '' ) );
    $notice   = [ 'success', 'Saved.' ];

    if ( ! empty( $_POST['disconnect'] ) ) {
        msmc_secret_set( 'bluesky', '' );
        delete_option( 'msmc_bluesky' );
        $notice = [ 'success', 'Disconnected: the handle and password are removed from this site.' ];
    } elseif ( $password !== '' && ! preg_match( '/^[a-z0-9]{4}(-[a-z0-9]{4}){3}$/i', $password ) ) {
        $notice = [ 'error', 'That is not an app password (they look like xxxx-xxxx-xxxx-xxxx). Nothing was saved. Never enter the account’s main password here.' ];
    } else {
        $old = msmc_bluesky_account();
        update_option( 'msmc_bluesky', [ 'handle' => $handle, 'checked' => '' ], false );
        if ( $password !== '' ) msmc_secret_set( 'bluesky', $password );
        if ( msmc_bluesky_ready() ) {
            try {
                $session = msmc_bluesky_client()->session();
                update_option( 'msmc_bluesky', [ 'handle' => $handle, 'checked' => current_time( 'Y-m-d H:i' ) ], false );
                $notice = [ 'success', 'Saved. Bluesky signed in as ' . $session['handle'] . '.' ];
            } catch ( Throwable $e ) {
                $notice = [ 'error', 'Saved, but ' . $e->getMessage() ];
            }
        }
    }
    set_transient( 'msmc_notice_' . get_current_user_id(), $notice, 60 );
    wp_safe_redirect( admin_url( 'admin.php?page=msmc-connections' ) );
    exit;
} );

/** The one-time message after a redirect */
function msmc_notice() {
    $key    = 'msmc_notice_' . get_current_user_id();
    $notice = get_transient( $key );
    if ( ! $notice ) return;
    delete_transient( $key );
    printf( '<div class="notice notice-%s is-dismissible"><p>%s</p></div>', esc_attr( $notice[0] ), esc_html( $notice[1] ) );
}

function msmc_settings_screen() {
    if ( ! current_user_can( 'manage_options' ) ) return;
    if ( function_exists( 'monospace_lm_area_assets' ) ) monospace_lm_area_assets();
    $a     = msmc_bluesky_account();
    $ready = msmc_bluesky_ready();
    $chip  = ! $ready ? [ 'is-empty', 'Not set up' ] : ( $a['checked'] !== '' ? [ 'is-on', 'Connected' ] : [ 'is-warn', 'Sign-in failed' ] );
    ?>
    <div class="wrap msmc">
        <h1>Connections</h1>
        <?php msmc_notice(); ?>
        <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
            <input type="hidden" name="action" value="msmc_settings">
            <?php wp_nonce_field( 'msmc_settings' ); ?>
            <div class="lm-areas"><div class="lm-panels">
                <details class="lm-panel" data-panel="bluesky">
                    <summary>
                        <span class="lm-t">Bluesky</span>
                        <span class="lm-chip <?php echo esc_attr( $chip[0] ); ?>"><?php echo esc_html( $chip[1] ); ?></span>
                        <span class="lm-sub"><?php echo esc_html( $a['handle'] !== '' ? '@' . $a['handle'] . ( $a['checked'] !== '' ? ' · last checked ' . $a['checked'] : '' ) : 'Enter a handle and an app password' ); ?></span>
                    </summary>
                    <div class="lm-body">
                        <p><label>Handle<br><input type="text" name="handle" class="regular-text" value="<?php echo esc_attr( $a['handle'] ); ?>" placeholder="name.bsky.social or your own domain" autocapitalize="none" autocorrect="off" spellcheck="false"></label></p>
                        <p><label>App password<br><input type="password" name="password" class="regular-text" value="" autocomplete="new-password" placeholder="<?php echo $ready ? 'Saved - leave empty to keep it' : 'xxxx-xxxx-xxxx-xxxx'; ?>"></label></p>
                        <p class="description">Make one in Bluesky under Settings → Privacy and security → App passwords. It is stored encrypted and never shown again. Saving signs in once to check it; nothing is posted.</p>
                        <p>
                            <button type="submit" class="button button-primary">Save and check</button>
                            <?php if ( $ready ) : ?><button type="submit" class="button button-link-delete" name="disconnect" value="1">Disconnect</button><?php endif; ?>
                        </p>
                    </div>
                </details>
            </div></div>
        </form>
        <p class="description">Facebook, Instagram, Threads, LinkedIn, Pinterest and TikTok are not built yet.</p>
    </div>
    <?php
}
