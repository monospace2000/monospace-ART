<?php
/**
 * Instagram (the Instagram API with Facebook Login, called "Unified login" in the App Dashboard): finding the Instagram
 * account of a Page, and publishing. No WordPress calls, like class-bluesky.php: the web requests (and the waiting) go
 * through callables given by the caller. The token is the Page's own token (it does not expire; MSMC_Facebook::connect()
 * makes it) and needs instagram_basic, instagram_content_publish and pages_read_engagement. The Instagram account must
 * be a Business or Creator account linked to the Page. (Meta closed the Instagram Login route to newer apps.)
 *
 * Instagram fetches each picture from a public address. One picture: a container, then media_publish. Several: a
 * container per picture, one for the carousel, then media_publish. Pictures must be between 4:5 and 1.91:1, and a
 * carousel crops every picture to the first one's shape - so the caller frames them all to one shape (frame()).
 * Before media_publish the container id is handed back to be stored: on a second attempt its status says whether the
 * first one arrived.
 */

class MSMC_Instagram {

    const GRAPH        = 'https://graph.facebook.com/v26.0';
    const MAX_CHARS    = 2200;
    const MAX_HASHTAGS = 30;
    const MAX_MENTIONS = 20;
    const MAX_IMAGES   = 10;
    const MAX_ALT      = 1000;
    const MAX_BLOB     = 8000000; // bytes per picture
    const MAX_WIDTH    = 1440;
    const TALLEST      = 0.8;     // width / height: 4:5
    const WIDEST       = 1.91;
    const POLLS        = 30;      // times a container is asked whether it is ready, 2 seconds apart

    private $http;
    private $token;
    private $user_id;
    private $wait;
    private $secrets = [];

    public function __construct( callable $http, $user_id = '', $token = '', ?callable $wait = null ) {
        $this->http    = $http;
        $this->user_id = (string) $user_id;
        $this->token   = (string) $token;
        $this->wait    = $wait ?: 'sleep';
        if ( $this->token !== '' ) $this->secrets[] = $this->token;
    }

    /* ---------- Text and shape rules (no requests) ---------- */

    /** The caption as posted. A link goes in as it is (owner, 2026-11-30), though Instagram does not make it clickable. */
    public static function message( $text, $link = '' ) {
        $text = trim( str_replace( [ "\r\n", "\r" ], "\n", (string) $text ) );
        $link = trim( (string) $link );
        // Not again when the text already holds the address (with or without https://www.)
        if ( $link !== '' && stripos( $text, preg_replace( '#^https?://(www\.)?#i', '', rtrim( $link, '/' ) ) ) === false ) {
            $text .= ( $text === '' ? '' : "\n\n" ) . $link;
        }
        return $text;
    }

    /** What stops this post from being sent, in plain words (empty = nothing) */
    public static function problems( $text, $link, array $images ) {
        $out  = [];
        $full = self::message( $text, $link );
        if ( ! $images ) $out[] = 'Instagram needs at least one picture (or untick Instagram).';
        if ( preg_match_all( '/./us', $full ) > self::MAX_CHARS ) $out[] = 'Too long for Instagram (2,200 characters).';
        if ( preg_match_all( '/(?<![\p{L}\p{N}_&])#[\p{L}\p{N}_]+/u', $full ) > self::MAX_HASHTAGS ) $out[] = 'Instagram takes up to 30 hashtags.';
        if ( preg_match_all( '/(?<![\p{L}\p{N}_.])@[\p{L}\p{N}_.]+/u', $full ) > self::MAX_MENTIONS ) $out[] = 'Instagram takes up to 20 @ mentions.';
        if ( count( $images ) > self::MAX_IMAGES ) $out[] = sprintf( 'Instagram takes up to %d pictures.', self::MAX_IMAGES );
        foreach ( array_values( $images ) as $i => $image ) {
            $alt = trim( (string) ( $image['alt'] ?? '' ) );
            if ( $alt === '' ) $out[] = sprintf( 'Picture %d has no alt text.', $i + 1 );
            elseif ( preg_match_all( '/./us', $alt ) > self::MAX_ALT ) $out[] = sprintf( 'Picture %d: Instagram takes up to 1,000 characters of alt text.', $i + 1 );
        }
        return $out;
    }

    /** The shape (width / height) a post gets: its first picture's, brought inside what Instagram accepts */
    public static function ratio( $width, $height ) {
        return min( self::WIDEST, max( self::TALLEST, $width / max( 1, $height ) ) );
    }

    /**
     * Where a whole picture sits on a canvas of that shape: nothing is cut off and nothing is made larger.
     *
     * @return array [ canvas width, canvas height, picture width, picture height, x, y ]
     */
    public static function frame( $width, $height, $ratio, $max_width = self::MAX_WIDTH ) {
        // The smallest canvas of that shape holding the picture; rounded inward so the shape stays within the limits
        if ( $width / $height > $ratio ) {
            $cw = $width;
            $ch = $width / $ratio;
        } else {
            $cw = $height * $ratio;
            $ch = $height;
        }
        $scale = min( 1, $max_width / $cw );
        $cw    = (int) round( $cw * $scale );
        $ch    = (int) round( $ch * $scale );
        if ( $cw / $ch < self::TALLEST ) $cw = (int) ceil( $ch * self::TALLEST - 1e-9 );
        if ( $cw / $ch > self::WIDEST ) $ch = (int) ceil( $cw / self::WIDEST - 1e-9 );
        $nw = min( $cw, max( 1, (int) round( $width * $scale ) ) );
        $nh = min( $ch, max( 1, (int) round( $height * $scale ) ) );
        // A pixel of difference is rounding, not a border
        if ( $cw - $nw <= 2 ) $nw = $cw;
        if ( $ch - $nh <= 2 ) $nh = $ch;
        return [ $cw, $ch, $nw, $nh, intdiv( $cw - $nw, 2 ), intdiv( $ch - $nh, 2 ) ];
    }

    /* ---------- The account ---------- */

    /** [ 'user_id', 'username' ] of the Instagram account linked to a Page (the token is that Page's) */
    public function account( $page_id ) {
        $r  = $this->get( '/' . rawurlencode( (string) $page_id ), [ 'fields' => 'instagram_business_account{id,username}' ] );
        $ig = $r[1]['instagram_business_account'] ?? [];
        if ( $r[0] === 200 && empty( $ig['id'] ) ) throw new RuntimeException( 'No Instagram account is linked to this Page. Link your Business account to the Page in the Page’s settings, then try again.' );
        if ( $r[0] !== 200 ) throw new RuntimeException( 'Could not read the Page’s Instagram account (the token needs instagram_basic): ' . $this->error_text( $r ) );
        return [ 'user_id' => (string) $ig['id'], 'username' => (string) ( $ig['username'] ?? '' ) ];
    }

    /* ---------- Publishing ---------- */

    /**
     * Was the container of an earlier attempt published? Returns the post (link as near as can be found) or null.
     * Throws when Instagram can't say, so that nothing is posted twice.
     */
    public function find( $container, $since, $username = '' ) {
        $r = $this->get( '/' . rawurlencode( $container ), [ 'fields' => 'status_code' ] );
        if ( $r[0] !== 200 || empty( $r[1]['status_code'] ) ) throw new RuntimeException( 'Could not check whether this was already posted (look at Instagram before trying again): ' . $this->error_text( $r ) );
        if ( $r[1]['status_code'] !== 'PUBLISHED' ) return null;

        $profile = 'https://www.instagram.com/' . ( $username !== '' ? rawurlencode( $username ) . '/' : '' );
        $found   = [ 'uri' => (string) $container, 'url' => $profile ];
        $list    = $this->get( '/' . $this->user_id . '/media', [ 'since' => $since - 120, 'limit' => 10 ] );
        // Newest first: the oldest one made since the attempt is the likeliest
        foreach ( array_reverse( (array) ( $list[1]['data'] ?? [] ) ) as $item ) {
            $m = $this->get( '/' . rawurlencode( (string) ( $item['id'] ?? '' ) ), [ 'fields' => 'permalink,timestamp' ] );
            if ( ! empty( $m[1]['permalink'] ) && strtotime( (string) ( $m[1]['timestamp'] ?? '' ) ) >= $since - 120 ) {
                return [ 'uri' => (string) $item['id'], 'url' => (string) $m[1]['permalink'] ];
            }
        }
        return $found;
    }

    /**
     * @param array         $images         each [ 'url' => public JPEG address, 'alt' => string ]
     * @param callable|null $before_publish given the container id, to store it before the step that makes it public
     * @return array [ 'uri' => media id, 'url' => permalink ]
     */
    public function publish( $text, $link, array $images, ?callable $before_publish = null, $username = '' ) {
        if ( $this->user_id === '' || $this->token === '' ) throw new RuntimeException( 'Instagram is not set up.' );
        $problems = self::problems( $text, $link, $images );
        if ( $problems ) throw new RuntimeException( implode( ' ', $problems ) );

        $images  = array_values( $images );
        $caption = self::message( $text, $link );

        if ( count( $images ) === 1 ) {
            $container = $this->container( [ 'image_url' => $images[0]['url'], 'alt_text' => trim( $images[0]['alt'] ), 'caption' => $caption ], 'The picture' );
        } else {
            $children = [];
            foreach ( $images as $i => $image ) {
                $children[] = $this->container( [ 'image_url' => $image['url'], 'alt_text' => trim( $image['alt'] ), 'is_carousel_item' => 'true' ], sprintf( 'Picture %d', $i + 1 ) );
            }
            $container = $this->container( [ 'media_type' => 'CAROUSEL', 'children' => implode( ',', $children ), 'caption' => $caption ], 'The set of pictures' );
        }

        if ( $before_publish ) call_user_func( $before_publish, $container );

        $r = $this->post( '/' . $this->user_id . '/media_publish', [ 'creation_id' => $container ] );
        if ( $r[0] !== 200 || empty( $r[1]['id'] ) ) throw new RuntimeException( 'Instagram did not publish the post: ' . $this->error_text( $r ) );
        $id = (string) $r[1]['id'];

        // It is posted now: failing to read its address must not count as a failed send
        $url = 'https://www.instagram.com/' . ( $username !== '' ? rawurlencode( $username ) . '/' : '' );
        try {
            $m = $this->get( '/' . $id, [ 'fields' => 'permalink' ] );
            if ( ! empty( $m[1]['permalink'] ) ) $url = (string) $m[1]['permalink'];
        } catch ( Throwable $e ) {
            // the profile address stays
        }
        return [ 'uri' => $id, 'url' => $url ];
    }

    /** Makes a container and waits until Instagram has fetched and checked it */
    private function container( array $fields, $what ) {
        $r = $this->post( '/' . $this->user_id . '/media', $fields );
        if ( $r[0] !== 200 || empty( $r[1]['id'] ) ) throw new RuntimeException( $what . ' was not accepted by Instagram: ' . $this->error_text( $r ) );
        $id = (string) $r[1]['id'];

        for ( $try = 0; $try < self::POLLS; $try++ ) {
            $s    = $this->get( '/' . $id, [ 'fields' => 'status_code,status' ] );
            $code = (string) ( $s[1]['status_code'] ?? '' );
            if ( $code === 'FINISHED' ) return $id;
            if ( $code === 'ERROR' || $code === 'EXPIRED' ) {
                throw new RuntimeException( $what . ' could not be processed by Instagram: ' . $this->hide( (string) ( $s[1]['status'] ?? $code ) ) );
            }
            call_user_func( $this->wait, 2 );
        }
        throw new RuntimeException( $what . ' was not ready after a minute. Nothing was posted; try again.' );
    }

    /* ---------- Requests ---------- */

    private function get( $path, array $params ) {
        $params['access_token'] = $this->token;
        return $this->send( 'GET', self::GRAPH . $path . '?' . http_build_query( $params, '', '&' ), [], null );
    }

    private function post( $path, array $params ) {
        $params['access_token'] = $this->token;
        return $this->send( 'POST', self::GRAPH . $path, [ 'Content-Type' => 'application/x-www-form-urlencoded' ], http_build_query( $params, '', '&' ) );
    }

    private function send( $method, $url, array $headers, $body ) {
        list( $status, $raw ) = call_user_func( $this->http, $method, $url, $headers, $body );
        $data = json_decode( (string) $raw, true );
        return [ (int) $status, is_array( $data ) ? $data : [] ];
    }

    private function hide( $message ) {
        foreach ( $this->secrets as $secret ) $message = str_replace( $secret, '[hidden]', $message );
        return $message;
    }

    /** Instagram's own words, never with the token in them */
    private function error_text( array $r ) {
        $msg = $this->hide( (string) ( $r[1]['error']['error_user_msg'] ?? $r[1]['error']['message'] ?? $r[1]['error_message'] ?? '' ) );
        return ( $msg !== '' ? $msg : 'no explanation' ) . ' (' . $r[0] . ')';
    }
}
