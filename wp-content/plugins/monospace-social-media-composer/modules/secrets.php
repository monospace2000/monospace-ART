<?php
/**
 * Passwords for the services: encrypted in the option msmc_secrets (libsodium; the key is derived from the wp-config
 * salts, so a database dump alone can't be read). Never shown again, never logged. Changing the salts means entering
 * them again.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

function msmc_secret_key() {
    return sodium_crypto_generichash( 'msmc|' . wp_salt( 'auth' ) . wp_salt( 'secure_auth' ), '', SODIUM_CRYPTO_SECRETBOX_KEYBYTES );
}

function msmc_secret_set( $name, $value ) {
    $all = (array) get_option( 'msmc_secrets', [] );
    if ( $value === '' ) {
        unset( $all[ $name ] );
    } else {
        $nonce        = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
        $all[ $name ] = base64_encode( $nonce . sodium_crypto_secretbox( $value, $nonce, msmc_secret_key() ) );
    }
    update_option( 'msmc_secrets', $all, false );
}

function msmc_secret_get( $name ) {
    $all = (array) get_option( 'msmc_secrets', [] );
    $raw = isset( $all[ $name ] ) ? base64_decode( (string) $all[ $name ], true ) : false;
    if ( $raw === false || strlen( $raw ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ) return '';
    $plain = sodium_crypto_secretbox_open( substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), msmc_secret_key() );
    return $plain === false ? '' : $plain;
}

/** [ 'handle', 'password', 'checked' => 'Y-m-d H:i' of the last successful test ] */
function msmc_bluesky_account() {
    $s = (array) get_option( 'msmc_bluesky', [] );
    return [ 'handle' => (string) ( $s['handle'] ?? '' ), 'password' => msmc_secret_get( 'bluesky' ), 'checked' => (string) ( $s['checked'] ?? '' ) ];
}

function msmc_bluesky_ready() {
    $a = msmc_bluesky_account();
    return $a['handle'] !== '' && $a['password'] !== '';
}

function msmc_bluesky_client() {
    $a = msmc_bluesky_account();
    return new MSMC_Bluesky( 'msmc_http', $a['handle'], $a['password'] );
}

/** [ 'page_id', 'page_name', 'token', 'checked' ] */
function msmc_facebook_account() {
    $s = (array) get_option( 'msmc_facebook', [] );
    return [ 'page_id' => (string) ( $s['page_id'] ?? '' ), 'page_name' => (string) ( $s['page_name'] ?? '' ), 'token' => msmc_secret_get( 'facebook' ), 'checked' => (string) ( $s['checked'] ?? '' ) ];
}

function msmc_facebook_ready() {
    $a = msmc_facebook_account();
    return $a['page_id'] !== '' && $a['token'] !== '';
}

function msmc_facebook_client() {
    $a = msmc_facebook_account();
    return new MSMC_Facebook( 'msmc_http', $a['page_id'], $a['token'] );
}

/** [ 'user_id', 'username', 'page_id', 'token' (the Page's), 'checked' ] */
function msmc_instagram_account() {
    $s = (array) get_option( 'msmc_instagram', [] );
    return [
        'user_id'  => (string) ( $s['user_id'] ?? '' ),
        'username' => (string) ( $s['username'] ?? '' ),
        'page_id'  => (string) ( $s['page_id'] ?? '' ),
        'token'    => msmc_secret_get( 'instagram' ),
        'checked'  => (string) ( $s['checked'] ?? '' ),
    ];
}

function msmc_instagram_ready() {
    $a = msmc_instagram_account();
    return $a['user_id'] !== '' && $a['token'] !== '';
}

function msmc_instagram_client() {
    $a = msmc_instagram_account();
    return new MSMC_Instagram( 'msmc_http', $a['user_id'], $a['token'] );
}

/** The transport for the platform classes: WordPress' HTTP API, with timeouts and no redirects */
function msmc_http( $method, $url, array $headers, $body ) {
    $r = wp_remote_request( $url, [ 'method' => $method, 'headers' => $headers, 'body' => $body, 'timeout' => 30, 'redirection' => 0 ] );
    if ( is_wp_error( $r ) ) throw new RuntimeException( 'Network problem: ' . $r->get_error_message() );
    return [ wp_remote_retrieve_response_code( $r ), wp_remote_retrieve_body( $r ) ];
}
