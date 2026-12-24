<?php
namespace TrinityForms;

defined( 'ABSPATH' ) || exit;

/**
 * What an AI assistant may see of an entry.
 *
 * Entries hold other people's personal data, so by default an assistant gets
 * contact details masked: emails keep only the first letter and the domain,
 * phone numbers their last two digits, names their initials, and addresses and
 * IP addresses are left out. Fields that should never leave the site (files,
 * passwords, card numbers, signatures) are always left out, whatever the
 * setting. Forms the owner ticked under "Never show to assistants" are left out
 * entirely: their entries are not listed and cannot be opened.
 *
 * Masking is about what the assistant reads. It is not access control: the
 * Abilities API still checks the signed-in user's own rights on every call.
 */
class AI_Privacy {

    /** Field types masked when contact details are hidden. */
    private const MASK_TYPES = [ 'email', 'phone', 'tel', 'name', 'first_name', 'last_name', 'address', 'ip' ];

    /** Field types never shown to an assistant. */
    private const NEVER_TYPES = [ 'file', 'upload', 'password', 'signature', 'credit_card', 'card', 'payment' ];

    /** Labels that mean "sensitive" even when the type says text. */
    private const NEVER_LABELS = '/password|passwort|contraseña|비밀번호|पासवर्ड|كلمة المرور|card number|cvv|cvc|iban|ssn|social security|passport|national id/iu';

    private const NAME_LABELS    = '/\b(name|nombre|nom|이름|성명|नाम)\b|الاسم/iu';
    private const PHONE_LABELS   = '/phone|mobile|tel\b|teléfono|telefono|전화|휴대폰|फ़ोन|फोन|मोबाइल|هاتف|جوال/iu';
    private const ADDRESS_LABELS = '/address|street|dirección|direccion|주소|पता|العنوان/iu';

    public static function settings(): array {
        return (array) get_option( 'trinity_forms_settings', [] );
    }

    /** True unless the owner chose to show contact details to assistants. */
    public static function masking(): bool {
        return empty( self::settings()['ai_show_contact'] );
    }

    /** Ids of the forms the owner hid from assistants. */
    public static function hidden_forms(): array {
        return array_values( array_filter( array_map( 'intval', (array) ( self::settings()['ai_hidden_forms'] ?? [] ) ) ) );
    }

    public static function form_hidden( int $form_id ): bool {
        return in_array( $form_id, self::hidden_forms(), true );
    }

    /** What kind of field this is for privacy: "never", "email", "phone", "name", "address" or "". */
    public static function field_kind( string $type, string $label ): string {
        // Form plugins spell types their own way: Fluent Forms says input_email
        // and input_name, others telephone, address_1, ip_address.
        $type = (string) preg_replace( '/^(input|field)_/', '', strtolower( $type ) );
        if ( in_array( $type, self::NEVER_TYPES, true ) || preg_match( '/file|upload|password|signature|credit|card/', $type ) || preg_match( self::NEVER_LABELS, $label ) ) {
            return 'never';
        }
        if ( false !== strpos( $type, 'email' ) ) {
            return 'email';
        }
        if ( preg_match( '/phone|^tel/', $type ) || preg_match( self::PHONE_LABELS, $label ) ) {
            return 'phone';
        }
        if ( preg_match( '/name$|^name/', $type ) || preg_match( self::NAME_LABELS, $label ) ) {
            return 'name';
        }
        if ( preg_match( '/address|^ip/', $type ) || preg_match( self::ADDRESS_LABELS, $label ) ) {
            return 'address';
        }
        return '';
    }

    public static function mask_email( string $email ): string {
        $email = trim( $email );
        $at    = strrpos( $email, '@' );
        if ( false === $at || 0 === $at ) {
            return '' === $email ? '' : '***';
        }
        return mb_substr( $email, 0, 1 ) . '***' . substr( $email, $at );
    }

    public static function mask_phone( string $phone ): string {
        $digits = preg_replace( '/\D+/', '', $phone );
        return strlen( (string) $digits ) < 3 ? '***' : '***' . substr( (string) $digits, -2 );
    }

    public static function mask_name( string $name ): string {
        $parts = preg_split( '/\s+/u', trim( $name ), -1, PREG_SPLIT_NO_EMPTY );
        return implode( ' ', array_map( static fn( $p ) => mb_substr( $p, 0, 1 ) . '.', (array) $parts ) );
    }

    /**
     * Mask what a contact field holds, by kind. Arrays (name parts, checkbox
     * lists) are joined first.
     */
    public static function mask_value( string $kind, string $value ): string {
        switch ( $kind ) {
            case 'email':
                return self::mask_email( $value );
            case 'phone':
                return self::mask_phone( $value );
            case 'name':
                return self::mask_name( $value );
            case 'address':
                return '[' . __( 'hidden', 'trinity-forms' ) . ']';
        }
        return $value;
    }

    /**
     * Take email addresses and phone numbers out of free text (a message, a
     * note, a title), after the exact contact values of the entry last passed
     * to prepare() (so "Jane Smith" in a message becomes "J. S.").
     *
     * Names are matched as names, not as letters: the parts used to be replaced
     * anywhere, in any case, so "ana@lopezcatering.mx" from Ana Lopez came out as
     * "a***@L.catering.mx" (23 Dec 2026; EntryVault had the same fix on 2 Nov,
     * "Team photo" became "Team P."). See name_rules().
     */
    public static function scrub( string $text ): string {
        if ( ! self::masking() || '' === $text ) {
            return $text;
        }
        foreach ( self::$known_pairs as $raw => $masked ) {
            if ( mb_strlen( (string) $raw ) >= 3 ) {
                $text = str_ireplace( (string) $raw, $masked, $text );
            }
        }
        $text = (string) preg_replace_callback( '/[\p{L}\p{N}._%+-]+@[\p{L}\p{N}.-]+\.\p{L}{2,}/u', static fn( $m ) => self::mask_email( $m[0] ), $text );
        $text = (string) preg_replace_callback( '/(?<![\p{L}\p{N}])\+?\d[\d\s().-]{6,}\d(?![\p{L}\p{N}])/u', static fn( $m ) => self::mask_phone( $m[0] ), $text );
        if ( ! self::$name_rules ) {
            return $text;
        }
        // Names are looked for only outside e-mail and web addresses:
        // "a***@LOPEZ.MX" must not become "a***@L.MX".
        $pieces = preg_split( '/([\p{L}\p{N}._%+*-]+@[\p{L}\p{N}.-]+\.\p{L}{2,}|https?:\/\/\S+|www\.\S+)/iu', $text, -1, PREG_SPLIT_DELIM_CAPTURE );
        if ( ! is_array( $pieces ) ) {
            return $text;
        }
        foreach ( $pieces as $i => $piece ) {
            if ( 1 === $i % 2 || '' === $piece ) {
                continue;
            }
            foreach ( self::$name_rules as $rule ) {
                $piece = (string) preg_replace_callback( $rule[0], static fn( $m ) => ( $m['pre'] ?? '' ) . $rule[1], $piece );
            }
            $pieces[ $i ] = $piece;
        }
        return implode( '', $pieces );
    }

    /** Scripts written without a space before particles/honorifics (김민준님, 王伟先生). */
    private const ATTACHED_SCRIPTS = '/[\p{Hangul}\p{Han}\p{Hiragana}\p{Katakana}\p{Thai}]/u';

    /** Honorifics that mark a short attached-script given name as a name. */
    private const HONORIFICS = '(?:님|씨|선생님|さん|様|さま|くん|君|ちゃん|先生|女士)';

    /** Letters, marks and digits: what may not touch a name for it to be a whole word. */
    private const WORD = '[\p{L}\p{M}\p{N}]';

    /**
     * A full stop right after a name, taken into the match: the masked name ends
     * in one, and "this is Ana Lopez. We" read "this is A. L.. We".
     */
    private const STOP = '\.?';

    /**
     * Patterns that find one name value in free text, longest first. The same
     * rules as EntryVault's AI_Privacy::name_rules().
     *
     * - The whole name ("Priya Photo", any case, any spacing) is always masked.
     * - One part on its own ("Photo") only as a whole word written as a name:
     *   capitalised or in capitals ("LOPEZ") in scripts with capitals, so
     *   "team photo" stays and "Photography" stays. Never inside an e-mail or web
     *   address (scrub() skips those). One-letter parts (initials) are left alone.
     * - Scripts without capitals: a whole word (Devanagari "राम" stays inside
     *   "आराम"); Arabic may carry a one-letter prefix (و، ب، ل، ك، ف).
     * - Korean, Chinese, Japanese and Thai attach particles: a part matches at
     *   its start; a two-letter part only before an honorific (지원님), since
     *   short words like 지원 ("support") are also given names.
     *
     * @return array<int,array{0:string,1:string,2?:bool}> [ regex, replacement, is the whole name ]
     */
    public static function name_rules( string $name ): array {
        $parts = preg_split( '/\s+/u', trim( $name ), -1, PREG_SPLIT_NO_EMPTY );
        $parts = is_array( $parts ) ? $parts : [];
        $rules = [];
        $lead  = '(?<!' . self::WORD . ')';
        $tail  = static fn( string $p ): string => preg_match( self::ATTACHED_SCRIPTS, $p ) ? '' : '(?!' . self::WORD . ')' . self::STOP;
        if ( count( $parts ) > 1 ) {
            $body    = implode( '\s+', array_map( static fn( $p ) => preg_quote( $p, '/' ), $parts ) );
            $rules[] = [ '/' . $lead . $body . $tail( (string) end( $parts ) ) . '/iu', self::mask_name( $name ), true ];
        }
        foreach ( $parts as $part ) {
            $len = mb_strlen( $part );
            if ( $len < 2 ) {
                continue;
            }
            $masked = mb_substr( $part, 0, 1 ) . '.';
            $q      = preg_quote( $part, '/' );
            if ( mb_strtolower( $part ) !== mb_strtoupper( $part ) ) {
                // Cased script: as the person wrote it (if capitalised), in title
                // case, or in capitals ("LOPEZ" is written as a name too). Not in
                // lower case: "Team photo" must stay for a sender called Photo.
                // The same as EntryVault (a9c30ba).
                $forms = [ mb_convert_case( $part, MB_CASE_TITLE, 'UTF-8' ), mb_strtoupper( $part ) ];
                if ( mb_substr( $part, 0, 1 ) !== mb_strtolower( mb_substr( $part, 0, 1 ) ) ) {
                    $forms[] = $part;
                }
                $alt     = implode( '|', array_map( static fn( $f ) => preg_quote( $f, '/' ), array_unique( $forms ) ) );
                $rules[] = [ '/' . $lead . '(?:' . $alt . ')(?!' . self::WORD . ')' . self::STOP . '/u', $masked ];
            } elseif ( preg_match( self::ATTACHED_SCRIPTS, $part ) ) {
                $after   = 1 === count( $parts ) || $len >= 3 ? '' : '(?=\s?' . self::HONORIFICS . ')';
                $rules[] = [ '/' . $lead . $q . $after . '/u', $masked ];
            } elseif ( preg_match( '/\p{Arabic}/u', $part ) ) {
                $rules[] = [ '/(?<!' . self::WORD . ')(?<pre>[وبلكف]?)' . $q . '(?!' . self::WORD . ')' . self::STOP . '/u', $masked ];
            } else {
                $rules[] = [ '/' . $lead . $q . '(?!' . self::WORD . ')' . self::STOP . '/u', $masked ];
            }
        }
        return $rules;
    }

    /** raw contact value => masked form, for the entry being prepared. */
    private static array $known_pairs = [];

    /** @var array<int,array{0:string,1:string}> name patterns for the entry being prepared */
    private static array $name_rules = [];

    /**
     * An entry's answers as an assistant may see them, labelled from the form.
     *
     * @param array<string,mixed> $values field id => stored value (Entries::values())
     * @return array{fields:array<int,array<string,string>>,left_out:int}
     */
    public static function prepare( Form $form, array $values ): array {
        $mask              = self::masking();
        self::$known_pairs = [];
        self::$name_rules  = [];
        $rows              = [];
        foreach ( $form->fields() as $field ) {
            $schema = (array) $field->config;
            $id     = (string) ( $schema['id'] ?? '' );
            if ( '' === $id || ! array_key_exists( $id, $values ) ) {
                continue;
            }
            $type = (string) ( $schema['type'] ?? '' );
            $map  = [];
            foreach ( (array) ( $schema['options'] ?? [] ) as $o ) {
                if ( is_array( $o ) && isset( $o['value'] ) ) {
                    $map[ (string) $o['value'] ] = (string) ( $o['label'] ?? $o['value'] );
                }
            }
            $rows[] = [
                'label' => (string) ( $schema['label'] ?? $id ),
                'type'  => $type,
                'value' => wp_strip_all_tags( Entries::display_value( $type, $values[ $id ], $map ) ),
            ];
        }
        // First pass: learn the contact values so free text can be scrubbed.
        $names = [];
        foreach ( $rows as $r ) {
            $kind = self::field_kind( $r['type'], $r['label'] );
            if ( $mask && in_array( $kind, [ 'email', 'phone', 'name', 'address' ], true ) && '' !== trim( $r['value'] ) ) {
                if ( 'name' === $kind ) {
                    $names[] = trim( $r['value'] );
                } else {
                    self::$known_pairs[ trim( $r['value'] ) ] = self::mask_value( $kind, $r['value'] );
                }
            }
        }
        uksort( self::$known_pairs, static fn( $a, $b ) => mb_strlen( (string) $b ) <=> mb_strlen( (string) $a ) );
        // Whole names before single parts, longest first ("Ana Lima" before "Ana").
        usort( $names, static fn( $a, $b ) => mb_strlen( $b ) <=> mb_strlen( $a ) );
        $whole = [];
        $parts = [];
        foreach ( $names as $n ) {
            foreach ( self::name_rules( $n ) as $rule ) {
                if ( ! empty( $rule[2] ) ) {
                    $whole[] = $rule;
                } else {
                    $parts[] = $rule;
                }
            }
        }
        self::$name_rules = array_merge( $whole, $parts );

        $out      = [];
        $left_out = 0;
        foreach ( $rows as $r ) {
            $kind = self::field_kind( $r['type'], $r['label'] );
            // Payment, product and hidden fields carry amounts and tracking data an
            // assistant has no need for.
            if ( 'never' === $kind || in_array( $r['type'], [ 'payment', 'total', 'product', 'hidden', 'shipping', 'quantity' ], true ) ) {
                $left_out++;
                continue;
            }
            $value = $r['value'];
            if ( $mask ) {
                $value = '' !== $kind ? self::mask_value( $kind, $value ) : self::scrub( $value );
            }
            $out[] = [ 'label' => $r['label'], 'type' => $r['type'], 'value' => $value ];
        }
        return [ 'fields' => $out, 'left_out' => $left_out ];
    }
}
