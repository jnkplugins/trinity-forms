<?php
namespace TrinityForms;

defined( "ABSPATH" ) || exit;
// phpcs:disable WordPress.DB.DirectDatabaseQuery -- custom-table data layer; direct $wpdb is required, results cached where practical.

class Notification_Engine {

    /**
     * Statuses whose entries are never resent. An entry in Spam or Trash was put
     * there on purpose; resending its emails while it stays there surprised people
     * (finding 18, 13 Nov 2026). Restore it first.
     */
    public const NO_RESEND = [ "spam", "trash" ];

    /** Whether "Resend notifications" may send for this entry; false for a missing one. */
    public static function can_resend( int $entry_id ): bool {
        global $wpdb;
        $status = $wpdb->get_var( $wpdb->prepare(
            "SELECT status FROM {$wpdb->prefix}trinity_forms_entries WHERE id = %d",
            $entry_id
        ) );
        return null !== $status && ! in_array( (string) $status, self::NO_RESEND, true );
    }

    /**
     * "Resend notifications" from the entry screen, the bulk action or the queue.
     * Checked again when a queued resend runs, because the entry may have been
     * marked as spam in between.
     *
     * @return bool Whether the notifications were sent.
     */
    public static function resend( int $entry_id ): bool {
        if ( ! self::can_resend( $entry_id ) ) {
            return false;
        }
        self::dispatch( $entry_id );
        return true;
    }

    /**
     * Send the notifications for an entry.
     *
     * @param int    $entry_id
     * @param string $event Which moment this is. Notifications opt into an event;
     *                      the default "submission" keeps every existing form
     *                      behaving exactly as before.
     */
    public static function dispatch( int $entry_id, string $event = "submission" ): void {
        global $wpdb;
        $form_id = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT form_id FROM {$wpdb->prefix}trinity_forms_entries WHERE id = %d",
            $entry_id
        ) );
        if ( ! $form_id ) {
            return;
        }
        $form = Form_Manager::get( $form_id );
        if ( ! $form ) {
            return;
        }

        foreach ( $form->notifications() as $notif ) {
            // Explicitly disabled, rather than deleted — turning one off to test
            // something should not mean retyping it afterwards.
            if ( isset( $notif["enabled"] ) && ! $notif["enabled"] ) {
                continue;
            }
            if ( ( $notif["event"] ?? "submission" ) !== $event ) {
                continue;
            }
            if ( ! self::should_send( $notif, $entry_id, $form ) ) {
                continue;
            }
            $to = self::resolve_recipients( $notif, $entry_id );
            if ( "" === $to ) {
                continue;
            }
            $to      = apply_filters( "trinity_forms_email_to",      $to, $entry_id, $notif );
            $subject = apply_filters( "trinity_forms_email_subject", self::plain( Merge_Tags::replace( (string) ( $notif["subject"] ?? "" ), $entry_id ) ), $entry_id, $notif );
            $body    = apply_filters( "trinity_forms_email_body",    self::with_direction( Merge_Tags::replace( self::body_html( (string) ( $notif["body"] ?? "" ) ), $entry_id ) ), $entry_id, $notif );

            $headers   = [ "Content-Type: text/html; charset=UTF-8" ];
            $from_name = self::plain( Merge_Tags::replace( (string) ( $notif["from_name"] ?? "" ), $entry_id ) );
            // A From name with no From email (the screen says to leave the email
            // blank) used to be dropped, so mail came from "WordPress". Set only the
            // name for this one send and keep the site's own address.
            $name_only = "" !== $from_name && empty( $notif["from_email"] )
                ? static fn() => $from_name
                : null;
            if ( ! empty( $notif["from_email"] ) ) {
                $from      = Merge_Tags::replace( (string) $notif["from_email"], $entry_id );
                // "Acme Support <forms@acme.com>" rather than a bare address: an
                // inbox shows the name, and a nameless From reads as machine spam.
                $headers[] = "" !== $from_name
                    ? sprintf( 'From: %s <%s>', $from_name, $from )
                    : "From: " . $from;
            }

            foreach ( [ "cc" => "Cc", "bcc" => "Bcc" ] as $key => $header ) {
                $list = trim( Merge_Tags::replace( (string) ( $notif[ $key ] ?? "" ), $entry_id ) );
                if ( "" !== $list ) {
                    $headers[] = $header . ": " . $list;
                }
            }
            // Reply-To is its own setting now. Deriving it from From meant the only
            // way to make Reply reach the sender was to send *as* the sender, which
            // fails SPF and puts the notification in spam. Falling back to from_email
            // keeps forms already configured that way behaving exactly as before.
            $reply_to = trim( (string) ( $notif["reply_to"] ?? "" ) );
            if ( $reply_to === "" ) {
                $reply_to = (string) ( $notif["from_email"] ?? "" );
            }
            if ( $reply_to !== "" ) {
                $reply_to = Merge_Tags::replace( $reply_to, $entry_id );
                if ( is_email( $reply_to ) ) {
                    $headers[] = "Reply-To: " . $reply_to;
                }
            }

            // The form's own uploads, when the notification asks for them, plus
            // whatever Pro adds through the filter (e.g. a submission PDF).
            $attachments = empty( $notif["attach_files"] ) ? [] : self::entry_files( $entry_id );
            $attachments = (array) apply_filters( "trinity_forms_email_attachments", $attachments, $entry_id, $notif );
            Mail_Check::begin();
            if ( $name_only ) {
                add_filter( "wp_mail_from_name", $name_only, 99 );
            }
            // A blank From name sends as the site title, like Contact Form 7, not as
            // WordPress's own "WordPress". Last, and only that exact default: an SMTP
            // plugin's From name (WP Mail SMTP fills in its own only when it still sees
            // "WordPress") is already in place by then, and ones that set it in
            // phpmailer_init run after this anyway.
            add_filter( "wp_mail_from_name", [ self::class, "site_title_for_default_name" ], PHP_INT_MAX );
            // A signature (a data: image) goes inside the mail as a picture the
            // mail app can show; most of them block data: images.
            $body = Mail_Images::begin( (string) $body );
            $sent = wp_mail( $to, $subject, $body, $headers, $attachments );
            Mail_Images::end();
            remove_filter( "wp_mail_from_name", [ self::class, "site_title_for_default_name" ], PHP_INT_MAX );
            if ( $name_only ) {
                remove_filter( "wp_mail_from_name", $name_only, 99 );
            }
            do_action( "trinity_forms_notification_sent", $entry_id, $notif["id"] ?? "", $sent );
            if ( $sent ) {
                Mail_Check::record_success();
                // "Handed to the mail server", not "delivered": a bounce after this
                // point never reaches WordPress.
                Logger::info( "notification", sprintf(
                    /* translators: 1: notification name, 2: email address(es). */
                    __( "Email \"%1\$s\" handed to the mail server for %2\$s", "trinity-forms" ),
                    (string) ( $notif["name"] ?? $subject ),
                    $to
                ), $entry_id );
            } else {
                // The reason comes from wp_mail_failed (Mail_Check::capture), which
                // used to be thrown away: "wp_mail returned false" told nobody what to fix.
                $reason = Mail_Check::reason();
                Logger::error( "notification", sprintf(
                    /* translators: %s: email address(es). */
                    __( "Email to %s could not be sent", "trinity-forms" ),
                    $to
                ), $entry_id, [ "to" => $to, "reason" => $reason ] );
                Mail_Check::record_failure( $form_id, $entry_id, $to, $reason );
                do_action( "trinity_forms_notification_failed", $entry_id, $notif, $to, $reason );
            }
        }
    }

    /**
     * Merge tags are escaped for the HTML body, so a subject or From name read
     * "Filmy Duniya &amp; Friends" and "Sean O&#039;Brien" in the inbox. Those are
     * plain-text headers: decode, and keep them on one line.
     */
    private static function plain( string $text ): string {
        $text = html_entity_decode( wp_specialchars_decode( $text, ENT_QUOTES ), ENT_QUOTES | ENT_HTML5, "UTF-8" );
        return trim( (string) preg_replace( "/[\r\n\t]+/", " ", $text ) );
    }

    /**
     * Work out who this notification actually goes to.
     *
     * Two modes. The default is a literal address list (merge tags allowed, which is
     * how {admin_email} has always worked). "Route to a field" instead sends to
     * whatever email the visitor typed into a chosen field — the autoresponder case,
     * which previously meant knowing that {email} happened to be the field's id.
     */
    private static function resolve_recipients( array $notif, int $entry_id ): string {
        if ( "field" === ( $notif["to_type"] ?? "email" ) ) {
            $field_id = (string) ( $notif["to_field"] ?? "" );
            if ( "" === $field_id ) {
                return "";
            }
            $payload = self::entry_payload( $entry_id );
            $value   = $payload[ $field_id ] ?? "";
            $value   = is_array( $value ) ? reset( $value ) : $value;
            $value   = trim( (string) $value );

            // Never send to something that isn't an address: a mistyped field id
            // would otherwise hand wp_mail() a person's name.
            return is_email( $value ) ? $value : "";
        }

        return Merge_Tags::replace( (string) ( $notif["to"] ?? "" ), $entry_id );
    }

    private static function should_send( array $notif, int $entry_id, ?Form $form = null ): bool {
        $cond = $notif["conditional"] ?? null;
        if ( ! $cond || empty( $cond["conditions"] ) ) {
            return true;
        }
        $payload = self::entry_payload( $entry_id );
        $faux    = new Field( [ "id" => "_notif", "type" => "hidden", "conditional" => $cond ] );
        return Conditional_Logic::is_visible( $faux, $payload, $form );
    }

    /**
     * Readable paths of the files uploaded with an entry.
     *
     * Only files still on disk and still under the uploads directory: a stale row
     * pointing anywhere else would either break wp_mail or, worse, attach something
     * that was never part of the submission.
     *
     * @return array<int,string>
     */
    private static function entry_files( int $entry_id ): array {
        global $wpdb;

        $rows = $wpdb->get_col( $wpdb->prepare(
            "SELECT filepath FROM {$wpdb->prefix}trinity_forms_files WHERE entry_id = %d",
            $entry_id
        ) );

        $out = [];

        foreach ( (array) $rows as $path ) {
            $path = (string) $path;
            if ( "" === $path ) {
                continue;
            }
            // Private root (2.4.1+) or uploads (older entries); nothing else. The
            // resolved path is what gets attached, so a row holding "../" or a
            // symlink can never reach outside those folders.
            $real = Private_Files::real_managed_path( $path );
            if ( "" !== $real && is_readable( $real ) ) {
                $out[] = $real;
            }
        }
        return $out;
    }

    /**
     * The notification body as HTML.
     *
     * Mail goes out as text/html, so the line breaks someone typed into the body box
     * collapsed into one paragraph ("Hi Meera, Thanks for writing. Your plan: Pro").
     * A body that already carries its own block markup is left exactly as written.
     */
    public static function body_html( string $body ): string {
        // "<{your_email}>" would reach the mail as an unknown tag around the
        // address and vanish; show the brackets as text.
        $body = (string) preg_replace( '/<(\{[a-z0-9_:.\-]+(?:[ =][^{}<>]*)?\})>/i', '&lt;$1&gt;', $body );
        if ( "" === trim( $body ) || preg_match( '/<(p|br|div|table|ul|ol|h[1-6])\b/i', $body ) ) {
            return $body;
        }
        return nl2br( str_replace( [ "\r\n", "\r" ], "\n", $body ), false );
    }

    /**
     * Give the mail body a text direction.
     *
     * The body is a bare fragment, so mail clients laid a Persian or Arabic
     * notification out left to right: colons and full stops jumped to the wrong
     * end of every "label: value" line. An RTL site says rtl; anywhere else the
     * client picks the direction from the text itself (dir="auto"), which keeps
     * English mail exactly as it was.
     */
    public static function with_direction( string $html ): string {
        if ( "" === trim( $html ) || preg_match( '/^\s*<(div|table|html|body)\b[^>]*\bdir=/i', $html ) ) {
            return $html;
        }
        return '<div dir="' . ( is_rtl() ? "rtl" : "auto" ) . '">' . $html . "</div>";
    }

    private static function entry_payload( int $entry_id ): array {
        global $wpdb;
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT field_id, value FROM {$wpdb->prefix}trinity_forms_entry_meta WHERE entry_id = %d",
            $entry_id
        ), ARRAY_A );
        $payload = [];
        foreach ( $rows as $r ) {
            $decoded = json_decode( (string) $r["value"], true );
            $payload[ $r["field_id"] ] = is_array( $decoded ) ? $decoded : $r["value"];
        }
        return $payload;
    }

    /**
     * wp_mail_from_name, for form emails only: WordPress's default "WordPress"
     * becomes the site title. Any other name (the notification's own, a From
     * header's, an SMTP plugin's) is left alone.
     */
    public static function site_title_for_default_name( $name ) {
        if ( "WordPress" !== $name ) {
            return $name;
        }
        $title = self::plain( (string) get_bloginfo( "name" ) );
        return "" !== trim( $title ) ? $title : $name;
    }
}
