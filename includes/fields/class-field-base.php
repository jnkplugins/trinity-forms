<?php
namespace TrinityForms\Fields;

defined( "ABSPATH" ) || exit;

abstract class Field_Base {

    abstract public function render( array $config, $value = null ): string;
    abstract public function sanitize( $raw, array $config );
    abstract public function validate( $value, array $config ): array;

    public function to_csv_value( $stored ): string {
        return is_array( $stored ) ? implode( ", ", $stored ) : (string) $stored;
    }

    public function block_attributes(): array {
        return [];
    }

    /**
     * Turn digits from other scripts into 0-9.
     *
     * A Persian or Bengali phone keyboard types ۰۹۱۲ or ০১৭১, Thai can type ๐๘๑.
     * The numeric fields used to keep only ASCII 0-9, so such a number was deleted
     * outright and the entry saved without it. Covers every Unicode decimal digit
     * (\p{Nd}); the Arabic decimal separator ٫ becomes a dot.
     */
    /**
     * Text in composed Unicode form (NFC), arrays walked.
     *
     * macOS pastes and some keyboards send decomposed text (NFD): "Hằng" as
     * a + two combining marks. Stored like that, a search for "Hằng" or "hang"
     * never finds it. Every answer passes through here before it is sanitised.
     *
     * @param mixed $value
     * @return mixed
     */
    public static function nfc( $value ) {
        if ( is_array( $value ) ) {
            return array_map( [ self::class, "nfc" ], $value );
        }
        if ( ! is_string( $value ) || "" === $value || ! class_exists( "\\Normalizer" ) || ! preg_match( "/[^\x00-\x7F]/", $value ) ) {
            return $value;
        }
        $n = \Normalizer::normalize( $value, \Normalizer::FORM_C );
        return false === $n ? $value : $n;
    }

    /**
     * A posted value as text. A visitor can post a list where one value is
     * expected (name[]=x); (string) on an array logs "Array to string
     * conversion" and stores "Array". A list or object reads as empty.
     *
     * @param mixed $raw
     */
    public static function text( $raw ): string {
        return is_scalar( $raw ) ? (string) $raw : "";
    }

    /**
     * array_is_list() without the function: WordPress only polyfills it from 6.5,
     * and Plugin Check measures against our Requires at least (6.2).
     *
     * @param array<mixed> $value
     */
    public static function is_list( array $value ): bool {
        return [] === $value || array_keys( $value ) === range( 0, count( $value ) - 1 );
    }

    /**
     * The Unicode code point of one UTF-8 character, in plain PHP so it needs
     * neither mbstring nor intl.
     */
    private static function code_point( string $char ): int {
        $b = array_values( (array) unpack( "C*", $char ) );
        switch ( count( $b ) ) {
            case 1:
                return $b[0];
            case 2:
                return ( ( $b[0] & 0x1F ) << 6 ) | ( $b[1] & 0x3F );
            case 3:
                return ( ( $b[0] & 0x0F ) << 12 ) | ( ( $b[1] & 0x3F ) << 6 ) | ( $b[2] & 0x3F );
            default:
                return ( ( $b[0] & 0x07 ) << 18 ) | ( ( $b[1] & 0x3F ) << 12 ) | ( ( $b[2] & 0x3F ) << 6 ) | ( $b[3] & 0x3F );
        }
    }

    public static function ascii_digits( string $value ): string {
        if ( "" === $value || ! preg_match( "/[^\x00-\x7F]/", $value ) ) {
            return $value;
        }
        $value = str_replace( "\u{066B}", ".", $value );
        $out   = preg_replace_callback(
            "/\p{Nd}/u",
            static function ( $m ) {
                if ( strlen( $m[0] ) === 1 ) {
                    return $m[0];
                }
                if ( class_exists( "IntlChar" ) ) {
                    $d = \IntlChar::charDigitValue( $m[0] );
                    return $d >= 0 ? (string) $d : $m[0];
                }
                // Without intl: Unicode lays every script's digits out as a run of ten.
                $cp = self::code_point( $m[0] );
                foreach ( [ 0x0660, 0x06F0, 0x07C0, 0x0966, 0x09E6, 0x0A66, 0x0AE6, 0x0B66, 0x0BE6, 0x0C66, 0x0CE6, 0x0D66, 0x0DE6, 0x0E50, 0x0ED0, 0x0F20, 0x1040, 0x1090, 0x17E0, 0x1810, 0xFF10 ] as $zero ) {
                    if ( $cp >= $zero && $cp <= $zero + 9 ) {
                        return (string) ( $cp - $zero );
                    }
                }
                return $m[0];
            },
            $value
        );
        return is_string( $out ) ? $out : $value;
    }

    /**
     * Standard label + control + help wrapper used by most field types.
     *
     * Every per-field presentation setting is applied here rather than in each of
     * the twenty-odd field classes — a css class, a column width or a description
     * position should not need twenty edits to add.
     */
    protected function wrap( array $config, string $control, ?string $help_override = null ): string {
        $id       = (string) ( $config["id"] ?? "" );
        $label    = (string) ( $config["label"] ?? "" );
        $help     = $help_override ?? (string) ( $config["help"] ?? "" );
        $required = ! empty( $config["required"] );

        $classes = [
            "trinity-forms-field",
            "trinity-forms-field-" . ( $config["type"] ?? "text" ),
        ];

        // Width is a layout choice expressed as a class so the stylesheet owns the
        // actual grid maths; anything unrecognised falls back to full width.
        $width = (string) ( $config["field_width"] ?? "" );
        if ( in_array( $width, [ "50", "33", "25" ], true ) ) {
            $classes[] = "trinity-forms-w-" . $width;
        }

        if ( ! empty( $config["css_class"] ) ) {
            // Author-supplied, so split and sanitize rather than trusting the string.
            foreach ( preg_split( '/\s+/', (string) $config["css_class"] ) as $custom ) {
                $custom = sanitize_html_class( $custom );
                if ( "" !== $custom ) {
                    $classes[] = $custom;
                }
            }
        }

        // The form's own wording for a failed check, read by public.js when the
        // browser flags the field (empty, wrong format) so the visitor sees it
        // instead of the browser's generic bubble.
        $custom_msg = trim( (string) ( $config["validation_message"] ?? "" ) );
        $msg_attr   = "" !== $custom_msg ? ' data-error-message="' . esc_attr( $custom_msg ) . '"' : "";

        $help_html = "" !== $help
            ? '<small class="trinity-forms-help" id="' . esc_attr( $id ) . '-help">' . esc_html( $help ) . "</small>"
            : "";
        $help_above = "above" === (string) ( $config["description_placement"] ?? "below" );

        // A grouped control (name parts, checkbox/radio groups, rating) has no single
        // element with this id, and <label for> pointing at nothing is invalid. Such
        // a field is a <fieldset> whose <legend> is the question, so a screen reader
        // says "Colour, group" before the first option rather than leaving the
        // options without their question (WCAG 1.3.1, 3.3.2).
        $targets_control = "" !== $id && (bool) preg_match( '/\sid="' . preg_quote( esc_attr( $id ), "/" ) . '"/', $control );
        $is_group        = "" !== $label && ! $targets_control;

        if ( $is_group ) {
            $described = "" !== $help ? ' aria-describedby="' . esc_attr( $id ) . '-help"' : "";
            $out       = '<fieldset class="' . esc_attr( implode( " ", array_merge( $classes, [ "trinity-forms-fieldset" ] ) ) ) . '" data-field-id="' . esc_attr( $id ) . '"' . $msg_attr . $described . '>';
            $out      .= '<legend id="' . esc_attr( $id ) . '-label" class="trinity-forms-legend">' . esc_html( $label ) . self::required_marker( $config, $required );
            // Radios carry `required` themselves, so the browser and screen readers
            // know; a checkbox group cannot (each box would become mandatory), and
            // the asterisk is hidden from assistive tech. Say it in words.
            if ( $required && "asterisk" === (string) ( $config["required_indicator"] ?? "asterisk" ) && ! preg_match( '/\srequired[\s\/>]/', $control ) ) {
                $out .= '<span class="trinity-forms-sr"> ' . esc_html__( "required", "trinity-forms" ) . "</span>";
            }
            $out .= "</legend>";
            $out .= $help_above ? $help_html . $control : $control . $help_html;
            return $out . "</fieldset>";
        }

        // Help text read out with its input. Most field classes never called
        // common_attrs(), so their descriptions were unattached prose; tie them
        // here, once, unless the control already points somewhere.
        if ( "" !== $help && "" !== $id ) {
            $control = (string) preg_replace_callback(
                '/<(input|select|textarea)\b([^>]*\sid="' . preg_quote( esc_attr( $id ), "/" ) . '"[^>]*)>/',
                static function ( $m ) use ( $id ) {
                    if ( false !== strpos( $m[2], "aria-describedby=" ) ) {
                        return $m[0];
                    }
                    $attrs = rtrim( $m[2], " /" );
                    $close = "/" === substr( rtrim( $m[2] ), -1 ) ? " />" : ">";
                    return "<" . $m[1] . $attrs . ' aria-describedby="' . esc_attr( $id ) . '-help"' . $close;
                },
                $control,
                1
            );
        }

        $out = '<div class="' . esc_attr( implode( " ", $classes ) ) . '" data-field-id="' . esc_attr( $id ) . '"' . $msg_attr . '>';
        if ( "" !== $label ) {
            $out .= '<label for="' . esc_attr( $id ) . '">';
            $out .= esc_html( $label ) . self::required_marker( $config, $required );
            $out .= "</label>";
        }
        if ( $help_above ) {
            $out .= $help_html;
        }
        $out .= $control;
        if ( ! $help_above ) {
            $out .= $help_html;
        }
        $out .= "</div>";
        return $out;
    }

    /**
     * How a required field is marked.
     *
     * The asterisk is a convention, not a rule: some forms mark the optional ones
     * instead, and on a form where nearly everything is required a column of
     * asterisks is noise. The marker is aria-hidden because the input already
     * carries `required`, and announcing "star" after every label is worse than
     * saying nothing.
     *
     * @param array<string,mixed> $config
     */
    protected static function required_marker( array $config, bool $required ): string {
        $style = (string) ( $config["required_indicator"] ?? "asterisk" );

        if ( "none" === $style ) {
            return "";
        }

        if ( "optional" === $style ) {
            // Inverted: mark what may be skipped rather than what may not.
            return $required
                ? ""
                : ' <span class="trinity-forms-optional">(' . esc_html__( "optional", "trinity-forms" ) . ")</span>";
        }

        if ( ! $required ) {
            return "";
        }

        if ( "text" === $style ) {
            return ' <span class="trinity-forms-required">(' . esc_html__( "required", "trinity-forms" ) . ")</span>";
        }

        return ' <span class="trinity-forms-required" aria-hidden="true">*</span>';
    }

    /**
     * The sub-label for one input of a composite field (name, address).
     *
     * Rendered as a real <label> tied to its input, and hidden visually rather than
     * removed when the form is set to "no sub-labels" — a first-name box with no
     * accessible name is a worse form, not a tidier one.
     *
     * @param array<string,mixed> $config
     */
    protected function sub_label( array $config, string $for, string $text ): string {
        $placement = (string) ( $config["sub_label_placement"] ?? "below" );
        $class     = "hidden" === $placement
            ? "screen-reader-text"
            : "trinity-forms-sub-label trinity-forms-sub-label-" . ( "above" === $placement ? "above" : "below" );

        return '<label class="' . esc_attr( $class ) . '" for="' . esc_attr( $for ) . '">' . esc_html( $text ) . "</label>";
    }

    /**
     * Extra input attributes shared by every field type.
     *
     * Returns a pre-escaped attribute fragment (with a leading space) or "".
     */
    protected function common_attrs( array $config ): string {
        $out = "";

        if ( ! empty( $config["autocomplete"] ) ) {
            $out .= ' autocomplete="' . esc_attr( (string) $config["autocomplete"] ) . '"';
        }
        // Point the input at its own help text so screen readers announce it, rather
        // than leaving the description as unattached prose next to the box.
        if ( ! empty( $config["help"] ) ) {
            $out .= ' aria-describedby="' . esc_attr( (string) ( $config["id"] ?? "" ) ) . '-help"';
        }
        return $out;
    }

    /**
     * Whether this field should be rendered for the current visitor.
     *
     * Distinct from conditional logic, which is about answers. This is about who is
     * looking: "logged_in" hides a field from anonymous visitors, "admin" keeps it
     * for staff only, and "hidden" renders it but never shows it (a carrier for a
     * dynamically-populated value).
     */
    public static function is_visible_to_user( array $config ): bool {
        switch ( (string) ( $config["visibility"] ?? "everyone" ) ) {
            case "logged_in":
                return is_user_logged_in();
            case "admin":
                return current_user_can( "manage_options" );
            default:
                return true;
        }
    }

    /** The HTML name attribute. Top-level fields nest under trinity_forms_fields[id]. */
    protected function attr_name( array $config ): string {
        return "trinity_forms_fields[" . ( $config["id"] ?? "" ) . "]";
    }

    /** Common min/max length and regex validation used by text-like fields. */
    protected function length_errors( $value, array $config ): array {
        $errors = [];
        $value  = (string) $value;
        $len    = function_exists( "mb_strlen" ) ? mb_strlen( $value ) : strlen( $value );

        if ( isset( $config["min_length"] ) && $config["min_length"] !== "" && $len > 0 && $len < (int) $config["min_length"] ) {
            $errors[] = sprintf(
                /* translators: %d: minimum number of characters. */
                __( "Must be at least %d characters.", "trinity-forms" ),
                (int) $config["min_length"]
            );
        }
        if ( isset( $config["max_length"] ) && $config["max_length"] !== "" && $len > (int) $config["max_length"] ) {
            $errors[] = sprintf(
                /* translators: %d: maximum number of characters. */
                __( "Must be %d characters or fewer.", "trinity-forms" ),
                (int) $config["max_length"]
            );
        }
        if ( ! empty( $config["pattern"] ) && $value !== "" ) {
            $pattern = "/" . str_replace( "/", "\\/", $config["pattern"] ) . "/u";
            $match   = @preg_match( $pattern, $value );
            if ( $match === 0 ) {
                $errors[] = (string) ( $config["pattern_message"] ?? __( "Invalid format.", "trinity-forms" ) );
            }
        }
        return $errors;
    }
}
