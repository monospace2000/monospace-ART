<?php
/**
 * Social > Connections: the Bluesky handle and app password, the Facebook Page and the Instagram token, each with a check on saving. Admin UI style (CLAUDE.md):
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

add_action( 'admin_post_msmc_facebook', function () {
    if ( ! current_user_can( 'manage_options' ) ) wp_die( 'Not allowed.' );
    check_admin_referer( 'msmc_facebook' );

    $field = function ( $name ) { return trim( sanitize_text_field( wp_unslash( $_POST[ $name ] ?? '' ) ) ); };

    if ( ! empty( $_POST['disconnect'] ) ) {
        msmc_secret_set( 'facebook', '' );
        delete_option( 'msmc_facebook' );
        $notice = [ 'success', 'Disconnected: the Page and its token are removed from this site.' ];
    } elseif ( ! preg_match( '/^\d+$/', $field( 'app_id' ) ) || $field( 'app_secret' ) === '' || $field( 'user_token' ) === '' ) {
        $notice = [ 'error', 'Fill in the app ID (digits), the app secret and the access token. Nothing was saved.' ];
    } else {
        try {
            $page = ( new MSMC_Facebook( 'msmc_http' ) )->connect( $field( 'app_id' ), $field( 'app_secret' ), $field( 'user_token' ), $field( 'page_name' ) );
            msmc_secret_set( 'facebook', $page['token'] );
            update_option( 'msmc_facebook', [ 'page_id' => $page['id'], 'page_name' => $page['name'], 'checked' => current_time( 'Y-m-d H:i' ) ], false );
            $notice = [ 'success', 'Connected to the Page ' . $page['name'] . '. Nothing was posted.' ];
        } catch ( Throwable $e ) {
            $notice = [ 'error', $e->getMessage() . ' Nothing was saved.' ];
        }
    }
    set_transient( 'msmc_notice_' . get_current_user_id(), $notice, 60 );
    wp_safe_redirect( admin_url( 'admin.php?page=msmc-connections' ) );
    exit;
} );

/** The Facebook panel, a form of its own */
function msmc_facebook_panel() {
    $a     = msmc_facebook_account();
    $ready = msmc_facebook_ready();
    ?>
    <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
        <input type="hidden" name="action" value="msmc_facebook">
        <?php wp_nonce_field( 'msmc_facebook' ); ?>
        <div class="lm-areas"><div class="lm-panels">
            <details class="lm-panel" data-panel="facebook">
                <summary>
                    <span class="lm-t">Facebook</span>
                    <span class="lm-chip <?php echo $ready ? 'is-on' : 'is-empty'; ?>"><?php echo $ready ? 'Connected' : 'Not set up'; ?></span>
                    <span class="lm-sub"><?php echo esc_html( $ready ? $a['page_name'] . ' · connected ' . $a['checked'] : 'Connect your Facebook Page' ); ?></span>
                </summary>
                <div class="lm-body">
                    <p><label>App ID<br><input type="text" name="app_id" class="regular-text" inputmode="numeric" autocomplete="off"></label></p>
                    <p><label>App secret<br><input type="password" name="app_secret" class="regular-text" autocomplete="new-password"></label></p>
                    <p><label>Access token from Graph API Explorer<br><input type="password" name="user_token" class="regular-text" autocomplete="new-password"></label></p>
                    <p><label>Page name (only if you manage more than one)<br><input type="text" name="page_name" class="regular-text" autocomplete="off"></label></p>
                    <p class="description">The app ID and secret are under your app’s settings at developers.facebook.com. In Graph API Explorer pick that app, add pages_show_list, pages_read_engagement, pages_manage_posts and business_management (without it a Page in a business portfolio may not be found), then generate the token and tick your Page. The app must be published, or only you see what it posts. Only the Page’s own token is kept, encrypted; the secret and your token are used once and not saved.</p>
                    <p>
                        <button type="submit" class="button button-primary">Connect Page</button>
                        <?php if ( $ready ) : ?><button type="submit" class="button button-link-delete" name="disconnect" value="1">Disconnect</button><?php endif; ?>
                    </p>
                </div>
            </details>
        </div></div>
    </form>
    <?php
}

add_action( 'admin_post_msmc_instagram', function () {
    if ( ! current_user_can( 'manage_options' ) ) wp_die( 'Not allowed.' );
    check_admin_referer( 'msmc_instagram' );

    $field = function ( $name ) { return trim( sanitize_text_field( wp_unslash( $_POST[ $name ] ?? '' ) ) ); };

    if ( ! empty( $_POST['disconnect'] ) ) {
        msmc_secret_set( 'instagram', '' );
        delete_option( 'msmc_instagram' );
        $notice = [ 'success', 'Disconnected: the account and its token are removed from this site.' ];
    } elseif ( ! preg_match( '/^\d+$/', $field( 'app_id' ) ) || $field( 'app_secret' ) === '' || $field( 'user_token' ) === '' ) {
        $notice = [ 'error', 'Fill in the app ID (digits), the app secret and the access token. Nothing was saved.' ];
    } else {
        try {
            $page = ( new MSMC_Facebook( 'msmc_http' ) )->connect( $field( 'app_id' ), $field( 'app_secret' ), $field( 'user_token' ), $field( 'page_name' ) );
            $me   = ( new MSMC_Instagram( 'msmc_http', '', $page['token'] ) )->account( $page['id'] );
            msmc_secret_set( 'instagram', $page['token'] );
            update_option( 'msmc_instagram', $me + [ 'page_id' => $page['id'], 'checked' => current_time( 'Y-m-d H:i' ) ], false );
            $notice = [ 'success', 'Connected to @' . $me['username'] . ' through the Page ' . $page['name'] . '. Nothing was posted.' ];
        } catch ( Throwable $e ) {
            $notice = [ 'error', $e->getMessage() . ' Nothing was saved.' ];
        }
    }
    set_transient( 'msmc_notice_' . get_current_user_id(), $notice, 60 );
    wp_safe_redirect( admin_url( 'admin.php?page=msmc-connections' ) );
    exit;
} );

/** The Instagram panel: the same Graph API Explorer steps as Facebook, with two more permissions */
function msmc_instagram_panel() {
    $a     = msmc_instagram_account();
    $ready = msmc_instagram_ready();
    ?>
    <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
        <input type="hidden" name="action" value="msmc_instagram">
        <?php wp_nonce_field( 'msmc_instagram' ); ?>
        <div class="lm-areas"><div class="lm-panels">
            <details class="lm-panel" data-panel="instagram">
                <summary>
                    <span class="lm-t">Instagram</span>
                    <span class="lm-chip <?php echo $ready ? 'is-on' : 'is-empty'; ?>"><?php echo $ready ? 'Connected' : 'Not set up'; ?></span>
                    <span class="lm-sub"><?php echo esc_html( $ready ? '@' . $a['username'] . ' · connected ' . $a['checked'] : 'Connect your Instagram account' ); ?></span>
                </summary>
                <div class="lm-body">
                    <p><label>App ID<br><input type="text" name="app_id" class="regular-text" inputmode="numeric" autocomplete="off"></label></p>
                    <p><label>App secret<br><input type="password" name="app_secret" class="regular-text" autocomplete="new-password"></label></p>
                    <p><label>Access token from Graph API Explorer<br><input type="password" name="user_token" class="regular-text" autocomplete="new-password"></label></p>
                    <p><label>Page name (only if you manage more than one)<br><input type="text" name="page_name" class="regular-text" autocomplete="off"></label></p>
                    <p class="description">Instagram posts go through the Facebook Page your Instagram account is linked to (a Business or Creator account). In Graph API Explorer pick your app, add instagram_basic, instagram_content_publish, pages_show_list, pages_read_engagement and business_management, then generate the token and tick your Page and your Instagram account. Only the Page’s own token is kept, encrypted; it does not expire. The secret and your token are used once and not saved. Saving checks the link; nothing is posted.</p>
                    <p>
                        <button type="submit" class="button button-primary">Connect Instagram</button>
                        <?php if ( $ready ) : ?><button type="submit" class="button button-link-delete" name="disconnect" value="1">Disconnect</button><?php endif; ?>
                    </p>
                </div>
            </details>
        </div></div>
    </form>
    <?php
}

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
        <?php msmc_facebook_panel(); ?>
        <?php msmc_instagram_panel(); ?>
        <p class="description">Threads, LinkedIn, Pinterest and TikTok are not built yet.</p>
    </div>
    <?php
}
