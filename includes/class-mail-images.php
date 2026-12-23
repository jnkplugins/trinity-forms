<?php
namespace TrinityForms;

defined( "ABSPATH" ) || exit;

/**
 * Pictures inside a form email (a drawn signature, Pro).
 *
 * An answer that is a picture is stored as a data: image. Gmail, Outlook and
 * most other mail apps block data: images, so the owner saw a broken picture or
 * the raw base64 text. Each one is sent as an inline attachment instead and the
 * body points at it with cid:. The picture travels inside the mail itself: no
 * public address for it exists, so nobody without the mail can open it, and the
 * mail app does not have to load anything from the site.
 */
class Mail_Images {

    private const PATTERN = '#(<img\b[^>]*?\bsrc\s*=\s*)(["\'])data:image/(png|jpe?g|gif);base64,([A-Za-z0-9+/=\s]+)\2#i';

    /** @var array<string,array{0:string,1:string}> cid => [ bytes, mime type ] */
    private static array $pending = [];

    /**
     * Swap the data: images of an HTML mail body for cid: references and keep
     * their bytes for the next wp_mail(). Call end() after it.
     */
    public static function begin( string $html ): string {
        self::$pending = [];
        $out = (string) preg_replace_callback(
            self::PATTERN,
            static function ( array $m ): string {
                $bytes = base64_decode( (string) preg_replace( '/\s+/', "", $m[4] ), true );
                if ( false === $bytes || "" === $bytes ) {
                    return $m[0];
                }
                $cid = "tf-" . substr( md5( $bytes ), 0, 16 ) . "@trinity-forms";
                self::$pending[ $cid ] = [ $bytes, "image/" . ( "jpg" === strtolower( $m[3] ) ? "jpeg" : strtolower( $m[3] ) ) ];
                return $m[1] . $m[2] . "cid:" . $cid . $m[2];
            },
            $html
        );
        if ( self::$pending ) {
            add_action( "phpmailer_init", [ self::class, "embed" ], 20 );
        }
        return $out;
    }

    /** @param \PHPMailer\PHPMailer\PHPMailer $phpmailer */
    public static function embed( $phpmailer ): void {
        $n = 0;
        foreach ( self::$pending as $cid => $image ) {
            $n++;
            $ext = "image/jpeg" === $image[1] ? "jpg" : substr( $image[1], 6 );
            $phpmailer->addStringEmbeddedImage( $image[0], $cid, "image-" . $n . "." . $ext, "base64", $image[1] );
        }
    }

    public static function end(): void {
        remove_action( "phpmailer_init", [ self::class, "embed" ], 20 );
        self::$pending = [];
    }
}
