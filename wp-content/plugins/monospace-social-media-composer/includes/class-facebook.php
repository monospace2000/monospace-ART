<?php
/**
 * Facebook Pages (Meta Graph API): connecting a Page and publishing to it. No WordPress calls, like class-bluesky.php:
 * the web requests go through a callable given by the caller.
 *
 * Text only or text + link: one /feed call. One picture: /photos. Several: each uploaded unpublished, then one /feed
 * post holding them. Pictures are sent as files, so the site does not have to be reachable by Meta.
 * Facebook has no record key to write twice, so before a second attempt the Page's recent posts are searched.
 */

class MSMC_Facebook {

    const GRAPH      = 'https://graph.facebook.com/v26.0';
    const MAX_CHARS  = 63206;
    const MAX_IMAGES = 10;
    const MAX_BLOB   = 3800000; // bytes per picture

    private $http;
    private $page_id;
    private $token;
    private $secrets = [];

    public function __construct( callable $http, $page_id = '', $token = '' ) {
        $this->http    = $http;
        $this->page_id = (string) $page_id;
        $this->token   = (string) $token;
        if ( $this->token !== '' ) $this->secrets[] = $this->token;
    }

    /** The text as posted. With pictures (or alone) the link has to be in the text; without pictures it becomes the card. */
    public static function message( $text, $link = '', $has_images = false ) {
        $text = trim( str_replace( [ "\r\n", "\r" ], "\n", (string) $text ) );
        $link = trim( (string) $link );
        if ( $link !== '' && $has_images && stripos( $text, preg_replace( '#^https?://(www\.)?#i', '', rtrim( $link, '/' ) ) ) === false ) {
            $text .= ( $text === '' ? '' : "\n\n" ) . $link;
        }
        return $text;
    }

    /** What stops this post from being sent, in plain words (empty = nothing) */
    public static function problems( $text, $link, array $images ) {
        $out  = [];
        $full = self::message( $text, $link, (bool) $images );
        if ( $full === '' && ! $images && trim( (string) $link ) === '' ) $out[] = 'The post is empty.';
        if ( preg_match_all( '/./us', $full ) > self::MAX_CHARS ) $out[] = 'Too long for Facebook.';
        if ( trim( (string) $link ) !== '' && ! preg_match( '#^https?://[^\s/]+\.[^\s]+$#i', trim( $link ) ) ) $out[] = 'The link must be a full address starting with https://';
        if ( count( $images ) > self::MAX_IMAGES ) $out[] = sprintf( 'Facebook takes up to %d pictures.', self::MAX_IMAGES );
        foreach ( array_values( $images ) as $i => $image ) {
            if ( trim( (string) ( $image['alt'] ?? '' ) ) === '' ) $out[] = sprintf( 'Picture %d has no alt text.', $i + 1 );
        }
        return $out;
    }

    /**
     * One-time connection: a short-lived user token (from Meta's Graph API Explorer) is exchanged for a long-lived one,
     * and the Page token taken from that does not expire. The app secret and user tokens are used here only.
     *
     * @param string $page_name only needed when the account manages several Pages
     * @return array [ 'id', 'name', 'token' ]
     */
    public function connect( $app_id, $app_secret, $user_token, $page_name = '' ) {
        $this->secrets = [ $app_secret, $user_token ];
        $r = $this->call( 'GET', '/oauth/access_token', [ 'grant_type' => 'fb_exchange_token', 'client_id' => $app_id, 'client_secret' => $app_secret, 'fb_exchange_token' => $user_token ] );
        if ( empty( $r[1]['access_token'] ) ) throw new RuntimeException( 'Facebook did not accept the app ID, app secret or token: ' . $this->error_text( $r ) );
        $long            = $r[1]['access_token'];
        $this->secrets[] = $long;

        $r = $this->call( 'GET', '/me/accounts', [ 'fields' => 'id,name,access_token', 'limit' => 100, 'access_token' => $long ] );
        if ( $r[0] !== 200 || ! isset( $r[1]['data'] ) ) throw new RuntimeException( 'Could not read your Pages: ' . $this->error_text( $r ) );
        $pages = array_values( array_filter( (array) $r[1]['data'], function ( $p ) { return ! empty( $p['id'] ) && ! empty( $p['access_token'] ); } ) );
        if ( ! $pages ) throw new RuntimeException( 'That token gives access to no Page. Make the token again and tick your Page and the three permissions.' );

        $want  = trim( (string) $page_name );
        $match = $want === '' ? $pages : array_values( array_filter( $pages, function ( $p ) use ( $want ) { return strcasecmp( (string) $p['name'], $want ) === 0 || (string) $p['id'] === $want; } ) );
        if ( count( $match ) !== 1 ) {
            throw new RuntimeException( 'Type the name of the Page to use. This account has: ' . implode( ', ', array_column( $pages, 'name' ) ) . '.' );
        }
        return [ 'id' => (string) $match[0]['id'], 'name' => (string) $match[0]['name'], 'token' => (string) $match[0]['access_token'] ];
    }

    /** A post with this text made since $since (Unix time), or null. Throws when the Page can't be read. */
    public function find( $message, $since ) {
        $r = $this->call( 'GET', '/' . $this->page_id . '/published_posts', [ 'fields' => 'id,message,permalink_url,created_time', 'limit' => 25, 'access_token' => $this->token ] );
        if ( $r[0] !== 200 || ! isset( $r[1]['data'] ) ) throw new RuntimeException( 'Could not check whether this was already posted: ' . $this->error_text( $r ) );
        foreach ( (array) $r[1]['data'] as $p ) {
            if ( trim( (string) ( $p['message'] ?? '' ) ) === $message && strtotime( (string) ( $p['created_time'] ?? '' ) ) >= $since - 120 ) {
                return [ 'uri' => (string) $p['id'], 'url' => (string) ( $p['permalink_url'] ?? self::web_url( $p['id'] ) ) ];
            }
        }
        return null;
    }

    /**
     * @param array $images each [ 'bytes' => JPEG data, 'alt' => string ]
     * @return array [ 'uri' => post id, 'url' => https://www.facebook.com/... ]
     */
    public function publish( $text, $link, array $images ) {
        if ( $this->page_id === '' || $this->token === '' ) throw new RuntimeException( 'Facebook is not set up.' );
        $problems = self::problems( $text, $link, $images );
        if ( $problems ) throw new RuntimeException( implode( ' ', $problems ) );

        $images  = array_values( $images );
        $message = self::message( $text, $link, (bool) $images );
        $feed    = '/' . $this->page_id . '/feed';

        if ( count( $images ) === 1 ) {
            $r  = $this->upload( $images[0], 1, [ 'caption' => $message, 'published' => 'true' ] );
            $id = (string) ( $r['post_id'] ?? $r['id'] );
        } else {
            $fields = [ 'message' => $message, 'access_token' => $this->token ];
            if ( ! $images && trim( (string) $link ) !== '' ) $fields['link'] = trim( $link );
            foreach ( $images as $i => $image ) {
                $r = $this->upload( $image, $i + 1, [ 'published' => 'false' ] );
                $fields[ 'attached_media[' . $i . ']' ] = json_encode( [ 'media_fbid' => (string) $r['id'] ] );
            }
            $r = $this->call( 'POST', $feed, $fields );
            if ( $r[0] !== 200 || empty( $r[1]['id'] ) ) throw new RuntimeException( 'Facebook did not accept the post: ' . $this->error_text( $r ) );
            $id = (string) $r[1]['id'];
        }
        return [ 'uri' => $id, 'url' => self::web_url( $id ) ];
    }

    public static function web_url( $id ) {
        return 'https://www.facebook.com/' . rawurlencode( (string) $id );
    }

    /* ---------- Requests ---------- */

    /** One picture as a file upload (multipart); returns Facebook's answer */
    private function upload( array $image, $number, array $fields ) {
        $fields  += [ 'alt_text_custom' => trim( (string) $image['alt'] ), 'access_token' => $this->token ];
        $boundary = 'msmc' . bin2hex( random_bytes( 12 ) );
        $body     = '';
        foreach ( $fields as $name => $value ) $body .= "--$boundary\r\nContent-Disposition: form-data; name=\"$name\"\r\n\r\n$value\r\n";
        $body .= "--$boundary\r\nContent-Disposition: form-data; name=\"source\"; filename=\"picture-$number.jpg\"\r\nContent-Type: image/jpeg\r\n\r\n" . $image['bytes'] . "\r\n--$boundary--\r\n";
        $r = $this->send( 'POST', self::GRAPH . '/' . $this->page_id . '/photos', [ 'Content-Type' => 'multipart/form-data; boundary=' . $boundary ], $body );
        if ( $r[0] !== 200 || empty( $r[1]['id'] ) ) throw new RuntimeException( sprintf( 'Picture %d would not upload: %s', $number, $this->error_text( $r ) ) );
        return $r[1];
    }

    private function call( $method, $path, array $params ) {
        $query = http_build_query( $params, '', '&' );
        if ( $method === 'GET' ) return $this->send( 'GET', self::GRAPH . $path . '?' . $query, [], null );
        return $this->send( $method, self::GRAPH . $path, [ 'Content-Type' => 'application/x-www-form-urlencoded' ], $query );
    }

    private function send( $method, $url, array $headers, $body ) {
        list( $status, $raw ) = call_user_func( $this->http, $method, $url, $headers, $body );
        $data = json_decode( (string) $raw, true );
        return [ (int) $status, is_array( $data ) ? $data : [] ];
    }

    /** Facebook's own words, never with a secret or token in them */
    private function error_text( array $r ) {
        $msg = (string) ( $r[1]['error']['error_user_msg'] ?? $r[1]['error']['message'] ?? '' );
        foreach ( $this->secrets as $secret ) if ( (string) $secret !== '' ) $msg = str_replace( $secret, '[hidden]', $msg );
        return ( $msg !== '' ? $msg : 'no explanation' ) . ' (' . $r[0] . ')';
    }
}
