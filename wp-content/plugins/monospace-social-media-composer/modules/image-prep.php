<?php
/**
 * A copy of a picture for Bluesky: JPEG, long edge up to 2000 px, under 950 KB, made in memory (nothing is written to
 * the media library). Re-encoding also drops the photo's metadata, including where it was taken.
 * The picture used is the one on the site (watermarked when the watermark plugin stamped it).
 */

if ( ! defined( 'ABSPATH' ) ) exit;

/** @return array|WP_Error [ 'bytes', 'width', 'height' ] */
function msmc_image_jpeg( $attachment_id, $max_edge = 2000, $max_bytes = MSMC_Bluesky::MAX_BLOB ) {
    if ( ! wp_attachment_is_image( $attachment_id ) ) return new WP_Error( 'msmc', 'One of the pictures is no longer in the media library.' );
    $file = (string) get_attached_file( $attachment_id );
    if ( ! $file || ! is_readable( $file ) ) return new WP_Error( 'msmc', 'A picture file was not found: ' . basename( $file ) );

    // A ready-made size is lighter to open than a large original (and is already turned the right way up)
    $info = image_get_intermediate_size( $attachment_id, '2048x2048' );
    if ( $info && ! empty( $info['file'] ) ) {
        $sized = trailingslashit( dirname( $file ) ) . $info['file'];
        if ( is_readable( $sized ) ) $file = $sized;
    }

    wp_raise_memory_limit( 'image' );
    $src = function_exists( 'imagecreatefromstring' ) ? @imagecreatefromstring( (string) file_get_contents( $file ) ) : false;
    if ( ! $src ) return new WP_Error( 'msmc', 'This picture could not be opened (JPEG, PNG or WebP works): ' . basename( $file ) );

    if ( function_exists( 'exif_read_data' ) && preg_match( '/\.jpe?g$/i', $file ) ) {
        $exif  = @exif_read_data( $file );
        $angle = [ 3 => 180, 6 => -90, 8 => 90 ][ (int) ( $exif['Orientation'] ?? 1 ) ] ?? 0;
        if ( $angle ) $src = imagerotate( $src, $angle, 0 );
    }

    $w    = imagesx( $src );
    $h    = imagesy( $src );
    $edge = min( $max_edge, max( $w, $h ) );
    do {
        $scale = $edge / max( $w, $h );
        $nw    = max( 1, (int) round( $w * $scale ) );
        $nh    = max( 1, (int) round( $h * $scale ) );
        $dst   = imagecreatetruecolor( $nw, $nh );
        imagefill( $dst, 0, 0, imagecolorallocate( $dst, 255, 255, 255 ) ); // transparency becomes white, not black
        imagecopyresampled( $dst, $src, 0, 0, 0, 0, $nw, $nh, $w, $h );
        foreach ( [ 90, 85, 80, 72 ] as $quality ) {
            ob_start();
            imagejpeg( $dst, null, $quality );
            $bytes = (string) ob_get_clean();
            if ( $bytes !== '' && strlen( $bytes ) <= $max_bytes ) return [ 'bytes' => $bytes, 'width' => $nw, 'height' => $nh ];
        }
        $edge = (int) floor( $edge * 0.82 );
    } while ( $edge >= 600 );

    return new WP_Error( 'msmc', 'This picture could not be made small enough: ' . basename( $file ) );
}
