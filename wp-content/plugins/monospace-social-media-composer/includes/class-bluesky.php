<?php
/**
 * Bluesky (AT Protocol): text rules and publishing. No WordPress calls (plan section 14): the web requests go through a
 * function handed in, so the whole class runs and is tested outside the site.
 *
 * $http( string $method, string $url, array $headers, ?string $body ) returns [ int status, string body ]
 * and throws on a network failure.
 */

class MSMC_Bluesky {

    const MAX_GRAPHEMES = 300;
    const MAX_BYTES     = 3000;
    const MAX_IMAGES    = 4;
    const MAX_BLOB      = 950000; // the limit is 1,000,000 bytes; stay under it
    const ENTRYWAY      = 'https://bsky.social';

    private $http;
    private $handle;
    private $password;
    private $session = null;

    public function __construct( callable $http, $handle, $password ) {
        $this->http     = $http;
        $this->handle   = ltrim( trim( (string) $handle ), '@' );
        $this->password = trim( (string) $password );
    }

    /* ---------- Text ---------- */

    public static function length( $text ) {
        if ( function_exists( 'grapheme_strlen' ) ) {
            $n = grapheme_strlen( $text );
            if ( is_int( $n ) ) return $n;
        }
        return preg_match_all( '/\X/u', $text );
    }

    /** The link as people see it: no https://, no www., no trailing slash */
    public static function link_label( $url ) {
        return rtrim( preg_replace( '#^https?://(www\.)?#i', '', trim( $url ) ), '/' );
    }

    /**
     * The text as it will be posted, plus its facets (clickable parts). Offsets are UTF-8 BYTE offsets - PHP's string
     * functions and PREG_OFFSET_CAPTURE count bytes, which is exactly what Bluesky wants.
     * $link is added on its own paragraph, shown short; left alone when the text already holds it.
     *
     * @return array [ 'text' => string, 'facets' => array ]
     */
    public static function compose( $text, $link = '' ) {
        $text   = trim( str_replace( [ "\r\n", "\r" ], "\n", (string) $text ) );
        $link   = trim( (string) $link );
        $facets = [];
        $taken  = []; // byte ranges already linked

        $add = function ( $start, $length, array $feature ) use ( &$facets, &$taken ) {
            $end = $start + $length;
            foreach ( $taken as $r ) if ( $start < $r[1] && $end > $r[0] ) return;
            $taken[]  = [ $start, $end ];
            $facets[] = [ 'index' => [ 'byteStart' => $start, 'byteEnd' => $end ], 'features' => [ $feature ] ];
        };

        if ( $link !== '' && stripos( $text, self::link_label( $link ) ) === false ) {
            $label = self::link_label( $link );
            $text .= ( $text === '' ? '' : "\n\n" );
            $add( strlen( $text ), strlen( $label ), [ '$type' => 'app.bsky.richtext.facet#link', 'uri' => $link ] );
            $text .= $label;
        }

        // Addresses written into the text: with https://, or a bare domain such as art.monospace.com/shop
        $url = '~(?<![@\w.\-/])(?:https?://[^\s<>"]+|(?:[a-z0-9](?:[a-z0-9\-]*[a-z0-9])?\.)+(?:com|net|org|art|edu|gov|io|nyc|co|us|nl|social|app)\b(?:/[^\s<>"]*)?)~iu';
        if ( preg_match_all( $url, $text, $m, PREG_OFFSET_CAPTURE ) ) {
            foreach ( $m[0] as $hit ) {
                $found = preg_replace( '/(?:[.,;:!?\'")\]]|’|”)+$/u', '', $hit[0] ); // punctuation after an address is not part of it
                $uri   = preg_match( '#^https?://#i', $found ) ? $found : 'https://' . $found;
                $add( $hit[1], strlen( $found ), [ '$type' => 'app.bsky.richtext.facet#link', 'uri' => $uri ] );
            }
        }

        // Hashtags: # after a space or at the start, not only digits
        if ( preg_match_all( '/(?<=^|\s)[#＃]([^\s#＃]+)/u', $text, $m, PREG_OFFSET_CAPTURE ) ) {
            foreach ( $m[0] as $i => $hit ) {
                $tag = preg_replace( '/[\p{P}]+$/u', '', $m[1][ $i ][0] );
                if ( $tag === '' || preg_match( '/^\d+$/', $tag ) || self::length( $tag ) > 64 ) continue;
                $hash = strlen( $hit[0] ) - strlen( $m[1][ $i ][0] );
                $add( $hit[1], $hash + strlen( $tag ), [ '$type' => 'app.bsky.richtext.facet#tag', 'tag' => $tag ] );
            }
        }

        usort( $facets, function ( $a, $b ) { return $a['index']['byteStart'] <=> $b['index']['byteStart']; } );
        return [ 'text' => $text, 'facets' => $facets ];
    }

    /** What stops this post from being sent, in plain words (empty = nothing) */
    public static function problems( $text, $link, array $images ) {
        $out  = [];
        $full = self::compose( $text, $link )['text'];
        if ( $full === '' && ! $images ) $out[] = 'The post is empty.';
        $n = self::length( $full );
        if ( $n > self::MAX_GRAPHEMES ) $out[] = sprintf( 'Too long for Bluesky: %d of %d characters (write a shorter text for Bluesky, or untick it).', $n, self::MAX_GRAPHEMES );
        elseif ( strlen( $full ) > self::MAX_BYTES ) $out[] = 'Too long for Bluesky (too many bytes - remove some emoji or special characters).';
        if ( trim( (string) $link ) !== '' && ! preg_match( '#^https?://[^\s/]+\.[^\s]+$#i', trim( $link ) ) ) $out[] = 'The link must be a full address starting with https://';
        if ( count( $images ) > self::MAX_IMAGES ) $out[] = sprintf( 'Bluesky takes up to %d pictures.', self::MAX_IMAGES );
        foreach ( array_values( $images ) as $i => $image ) {
            if ( trim( (string) ( $image['alt'] ?? '' ) ) === '' ) $out[] = sprintf( 'Picture %d has no alt text.', $i + 1 );
        }
        return $out;
    }

    /** A record key (TID): made once per post and kept, so a second attempt writes the same record, never a second post */
    public static function new_rkey() {
        $chars = '234567abcdefghijklmnopqrstuvwxyz';
        $n     = ( (int) floor( microtime( true ) * 1000000 ) << 10 ) | random_int( 0, 1023 );
        $out   = '';
        for ( $i = 0; $i < 13; $i++ ) {
            $out = $chars[ $n & 31 ] . $out;
            $n >>= 5;
        }
        return $out;
    }

    public static function web_url( $handle, $rkey ) {
        return 'https://bsky.app/profile/' . rawurlencode( $handle ) . '/post/' . rawurlencode( $rkey );
    }

    /* ---------- Requests ---------- */

    /** Signs in (once). Returns [ 'did', 'handle', 'jwt', 'service' ] */
    public function session() {
        if ( $this->session ) return $this->session;
        if ( $this->handle === '' || $this->password === '' ) throw new RuntimeException( 'Bluesky is not set up: handle or app password missing.' );
        $r = $this->call( 'POST', self::ENTRYWAY . '/xrpc/com.atproto.server.createSession', [ 'Content-Type' => 'application/json' ], json_encode( [ 'identifier' => $this->handle, 'password' => $this->password ] ) );
        if ( $r[0] !== 200 || empty( $r[1]['accessJwt'] ) || empty( $r[1]['did'] ) ) throw new RuntimeException( 'Bluesky sign-in failed: ' . $this->error_text( $r ) );

        // The account's own server, when the answer names one
        $service = self::ENTRYWAY;
        foreach ( (array) ( $r[1]['didDoc']['service'] ?? [] ) as $s ) {
            $end = (string) ( $s['serviceEndpoint'] ?? '' );
            if ( ( $s['type'] ?? '' ) === 'AtprotoPersonalDataServer' && preg_match( '#^https://[a-z0-9.\-]+\.(?:bsky\.network|bsky\.social)/?$#i', $end ) ) $service = rtrim( $end, '/' );
        }
        return $this->session = [ 'did' => $r[1]['did'], 'handle' => $r[1]['handle'] ?? $this->handle, 'jwt' => $r[1]['accessJwt'], 'service' => $service ];
    }

    /** Is this record already there? */
    public function find( $rkey ) {
        $s = $this->session();
        $q = http_build_query( [ 'repo' => $s['did'], 'collection' => 'app.bsky.feed.post', 'rkey' => $rkey ] );
        $r = $this->call( 'GET', $s['service'] . '/xrpc/com.atproto.repo.getRecord?' . $q, [ 'Authorization' => 'Bearer ' . $s['jwt'] ], null );
        if ( $r[0] === 200 && ! empty( $r[1]['uri'] ) ) return [ 'uri' => $r[1]['uri'], 'url' => self::web_url( $s['handle'], $rkey ) ];
        if ( ( $r[1]['error'] ?? '' ) === 'RecordNotFound' ) return null;
        // Unknown answer: do not guess - posting now could post twice
        throw new RuntimeException( 'Could not check whether this was already posted: ' . $this->error_text( $r ) );
    }

    /**
     * @param array  $images each [ 'bytes' => JPEG data, 'alt' => string, 'width' => int, 'height' => int ]
     * @param string $rkey   from new_rkey(), stored by the caller BEFORE this call
     * @return array [ 'uri' => at://..., 'url' => https://bsky.app/..., 'already' => true when an earlier attempt had arrived ]
     */
    public function publish( $text, $link, array $images, $rkey, $langs = [ 'en' ] ) {
        $problems = self::problems( $text, $link, $images );
        if ( $problems ) throw new RuntimeException( implode( ' ', $problems ) );

        if ( $already = $this->find( $rkey ) ) return $already + [ 'already' => true ];

        $s     = $this->session();
        $post  = self::compose( $text, $link );
        $record = [
            '$type'     => 'app.bsky.feed.post',
            'text'      => $post['text'],
            'createdAt' => gmdate( 'Y-m-d\TH:i:s.000\Z' ),
            'langs'     => array_values( $langs ),
        ];
        if ( $post['facets'] ) $record['facets'] = $post['facets'];

        $embedded = [];
        foreach ( array_values( $images ) as $i => $image ) {
            if ( strlen( $image['bytes'] ) > 1000000 ) throw new RuntimeException( sprintf( 'Picture %d is over Bluesky’s 1 MB limit.', $i + 1 ) );
            $r = $this->call( 'POST', $s['service'] . '/xrpc/com.atproto.repo.uploadBlob', [ 'Authorization' => 'Bearer ' . $s['jwt'], 'Content-Type' => 'image/jpeg' ], $image['bytes'] );
            if ( $r[0] !== 200 || empty( $r[1]['blob'] ) ) throw new RuntimeException( sprintf( 'Picture %d would not upload: %s', $i + 1, $this->error_text( $r ) ) );
            $one = [ 'image' => $r[1]['blob'], 'alt' => trim( $image['alt'] ) ];
            if ( ! empty( $image['width'] ) && ! empty( $image['height'] ) ) $one['aspectRatio'] = [ 'width' => (int) $image['width'], 'height' => (int) $image['height'] ];
            $embedded[] = $one;
        }
        if ( $embedded ) $record['embed'] = [ '$type' => 'app.bsky.embed.images', 'images' => $embedded ];

        $body = json_encode( [ 'repo' => $s['did'], 'collection' => 'app.bsky.feed.post', 'rkey' => $rkey, 'record' => $record ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
        $r    = $this->call( 'POST', $s['service'] . '/xrpc/com.atproto.repo.createRecord', [ 'Authorization' => 'Bearer ' . $s['jwt'], 'Content-Type' => 'application/json' ], $body );
        if ( $r[0] !== 200 || empty( $r[1]['uri'] ) ) throw new RuntimeException( 'Bluesky did not accept the post: ' . $this->error_text( $r ) );
        return [ 'uri' => $r[1]['uri'], 'url' => self::web_url( $s['handle'], $rkey ) ];
    }

    private function call( $method, $url, array $headers, $body ) {
        list( $status, $raw ) = call_user_func( $this->http, $method, $url, $headers, $body );
        $data = json_decode( (string) $raw, true );
        return [ (int) $status, is_array( $data ) ? $data : [] ];
    }

    /** The service's own words, never with the password or a token in them */
    private function error_text( array $r ) {
        $msg = (string) ( $r[1]['message'] ?? $r[1]['error'] ?? '' );
        foreach ( [ $this->password, $this->session['jwt'] ?? '' ] as $secret ) if ( $secret !== '' ) $msg = str_replace( $secret, '[hidden]', $msg );
        if ( $r[0] === 429 ) $msg = 'too many requests - try again later';
        return ( $msg !== '' ? $msg : 'no explanation' ) . ' (' . $r[0] . ')';
    }
}
