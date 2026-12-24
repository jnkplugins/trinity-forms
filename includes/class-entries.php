<?php
namespace TrinityForms;

defined( "ABSPATH" ) || exit;
// phpcs:disable WordPress.DB.DirectDatabaseQuery -- custom-table data layer; direct $wpdb is required and these are admin-side, uncached by design.

/**
 * Query + mutation layer for entries.
 *
 * Everything that reads or changes an entry row goes through here: the admin list
 * view, the bulk-action handlers, the REST routes and the cron purge. Before this
 * class the list view built its own SQL inline, which is why "search" and "bulk"
 * had nowhere to live — a second caller would have meant a second copy of the
 * WHERE builder.
 *
 * Status vs. view: `status` is the stored column ('completed', 'pending', 'spam',
 * 'trash', 'partial', …). A *view* is what the filter bar offers — most views map
 * to a status, but "unread" and "starred" are flags that cut across statuses, so
 * they are handled separately in build_where().
 */
class Entries {

    /** Views that are flags rather than stored statuses. */
    public const FLAG_VIEWS = [ "unread", "starred" ];

    /** Statuses hidden from the default "all" view — they have their own tabs. */
    public const HIDDEN_FROM_ALL = [ "spam", "trash", "partial" ];

    /**
     * Statuses that count as a real, finished submission: what Results, the forms
     * list and front-end Views report on. An approved entry is a completed one that
     * a reviewer has looked at, so it counts too.
     *
     * @return array<int,string>
     */
    public static function counted_statuses(): array {
        return array_values( array_unique( (array) apply_filters( "trinity_forms_counted_statuses", [ "completed", "approved" ] ) ) );
    }

    /** SQL list of HIDDEN_FROM_ALL, e.g. 'spam','trash','partial'. Constants only, never input. */
    private static function hidden_sql(): string {
        return "'" . implode( "','", self::HIDDEN_FROM_ALL ) . "'";
    }

    /** Human label for a stored payment status ("pending" reads "Pending", "none" reads "No payment"). */
    public static function payment_label( string $status ): string {
        $map = [
            "paid"     => __( "Paid", "trinity-forms" ),
            "pending"  => __( "Pending", "trinity-forms" ),
            "failed"   => __( "Failed", "trinity-forms" ),
            "refunded" => __( "Refunded", "trinity-forms" ),
            "none"     => __( "No payment", "trinity-forms" ),
            ""         => __( "No payment", "trinity-forms" ),
        ];
        return $map[ $status ] ?? ucfirst( str_replace( [ "_", "-" ], " ", $status ) );
    }

    /** Human label for a stored status slug ("pending_review" reads "Pending review"). */
    public static function status_label( string $status ): string {
        $map = [
            "completed"      => __( "Completed", "trinity-forms" ),
            "pending"        => __( "Pending", "trinity-forms" ),
            "spam"           => __( "Spam", "trinity-forms" ),
            "trash"          => __( "Trash", "trinity-forms" ),
            "partial"        => __( "Partial", "trinity-forms" ),
            "failed"         => __( "Failed", "trinity-forms" ),
            "pending_review" => __( "Pending review", "trinity-forms" ),
            "approved"       => __( "Approved", "trinity-forms" ),
            "rejected"       => __( "Rejected", "trinity-forms" ),
        ];
        $label = $map[ $status ] ?? ucfirst( str_replace( [ "_", "-" ], " ", $status ) );
        return (string) apply_filters( "trinity_forms_entry_status_label", $label, $status );
    }

    /**
     * Every status an entry may hold.
     *
     * Filterable so premium features can add their own (moderation contributes
     * pending_review / approved / rejected) without set_status() growing a hard-coded
     * list that the free build would also have to carry.
     *
     * @return array<int,string>
     */
    public static function statuses(): array {
        return (array) apply_filters(
            "trinity_forms_entry_statuses",
            [ "completed", "pending", "spam", "trash", "partial", "failed" ]
        );
    }

    public static function table(): string {
        global $wpdb;
        return $wpdb->prefix . "trinity_forms_entries";
    }

    public static function meta_table(): string {
        global $wpdb;
        return $wpdb->prefix . "trinity_forms_entry_meta";
    }

    /**
     * Build the shared WHERE clause + bound params for a set of list filters.
     *
     * @param array<string,mixed> $args
     * @return array{0:string,1:array<int,mixed>}
     */
    private static function build_where( array $args ): array {
        global $wpdb;

        $where  = [ "1=1" ];
        $params = [];

        $form_id = (int) ( $args["form_id"] ?? 0 );
        if ( $form_id > 0 ) {
            $where[]  = "e.form_id = %d";
            $params[] = $form_id;
        }
        // Several forms at once (a Pro View over more than one form).
        $form_ids = array_values( array_filter( array_map( "absint", (array) ( $args["form_ids"] ?? [] ) ) ) );
        if ( $form_ids ) {
            $where[] = "e.form_id IN (" . implode( ",", array_fill( 0, count( $form_ids ), "%d" ) ) . ")";
            array_push( $params, ...$form_ids );
        }
        // Only / never these entries (Pro View pinned entries).
        foreach ( [ "include_ids" => "IN", "exclude_ids" => "NOT IN" ] as $key => $op ) {
            if ( ! array_key_exists( $key, $args ) ) {
                continue;
            }
            $list = array_values( array_filter( array_map( "absint", (array) $args[ $key ] ) ) );
            if ( ! $list ) {
                if ( "IN" === $op ) {
                    $where[] = "1=0";
                }
                continue;
            }
            $where[] = "e.id {$op} (" . implode( ",", array_fill( 0, count( $list ), "%d" ) ) . ")";
            array_push( $params, ...$list );
        }

        $view = (string) ( $args["view"] ?? "" );
        if ( "unread" === $view ) {
            $where[] = "e.is_read = 0";
            $where[] = "e.status NOT IN (" . self::hidden_sql() . ")";
        } elseif ( "starred" === $view ) {
            $where[] = "e.is_starred = 1";
            $where[] = "e.status NOT IN (" . self::hidden_sql() . ")";
        } elseif ( "counted" === $view ) {
            // Finished submissions only (completed, approved): what a public View shows.
            $counted = self::counted_statuses();
            $where[] = "e.status IN (" . implode( ",", array_fill( 0, count( $counted ), "%s" ) ) . ")";
            array_push( $params, ...$counted );
        } elseif ( "" !== $view && "all" !== $view ) {
            $where[]  = "e.status = %s";
            $params[] = $view;
        } else {
            // "All" deliberately excludes spam and trash: they are destinations, not
            // part of the working set. Without this, emptying a big spam queue makes
            // the default view useless.
            $where[] = "e.status NOT IN (" . self::hidden_sql() . ")";
        }

        $payment = (string) ( $args["payment_status"] ?? "" );
        if ( "" !== $payment ) {
            $where[]  = "e.payment_status = %s";
            $params[] = $payment;
        }

        // Scoping to one submitter. -1 is the deliberate "nobody" value: a front-end
        // View set to "only my entries" and read by a logged-out visitor must return
        // nothing, not everything.
        if ( isset( $args["user_id"] ) ) {
            $where[]  = "e.user_id = %d";
            $params[] = (int) $args["user_id"];
        }

        $from = (string) ( $args["date_from"] ?? "" );
        if ( "" !== $from ) {
            // The owner's days are site days; the column is UTC.
            $where[]  = "e.submitted_at >= %s";
            $params[] = Dates::day_bound( $from );
        }
        $to = (string) ( $args["date_to"] ?? "" );
        if ( "" !== $to ) {
            $where[]  = "e.submitted_at <= %s";
            $params[] = Dates::day_bound( $to, true );
        }

        $search = trim( (string) ( $args["search"] ?? "" ) );
        if ( "" !== $search ) {
            // EXISTS rather than a JOIN: an entry with three matching field values
            // must still be one row, and a JOIN would triple it (and break the count).
            $meta_table = self::meta_table();
            $likes      = self::search_patterns( $search );
            $column     = self::search_column( "m.value", $search );
            // "search_fields" limits the match to these fields (a front-end View
            // searches only what it shows); an empty list matches no field value.
            // Without it every value counts.
            $limited    = array_key_exists( "search_fields", $args );
            $fields     = array_values( array_filter( array_map( "strval", (array) ( $args["search_fields"] ?? [] ) ), "strlen" ) );
            $any        = [];
            if ( ! $limited || $fields ) {
                $in    = $limited ? " AND m.field_id IN (" . implode( ",", array_fill( 0, count( $fields ), "%s" ) ) . ")" : "";
                $any[] = "EXISTS (
                    SELECT 1 FROM {$meta_table} m
                    WHERE m.entry_id = e.id{$in} AND ( " . implode( " OR ", array_fill( 0, count( $likes ), "{$column} LIKE %s" ) ) . " )
                )";
                array_push( $params, ...$fields, ...$likes );
            }
            $any[]      = "e.id = %d";
            $where[]    = "( " . implode( " OR ", $any ) . " )";
            $params[]   = ctype_digit( $search ) ? (int) $search : 0;
        }

        // Per-field filters: "answer to field X starts with A", "answer to field Y
        // is exactly Z". Same EXISTS shape as the keyword search, and for the same
        // reason — a filter must narrow the list, not multiply its rows.
        foreach ( (array) ( $args["field_filters"] ?? [] ) as $field_id => $filter ) {
            $field_id = (string) $field_id;
            $filter   = is_array( $filter ) ? $filter : [ "value" => $filter ];
            $value    = (string) ( $filter["value"] ?? "" );
            if ( "" === $field_id || "" === $value ) {
                continue;
            }

            $meta_table = self::meta_table();
            switch ( (string) ( $filter["compare"] ?? "equals" ) ) {
                case "starts_with":
                    $test  = "m.value LIKE %s";
                    $bound = $wpdb->esc_like( $value ) . "%";
                    break;
                case "contains":
                    $test  = "m.value LIKE %s";
                    $bound = "%" . $wpdb->esc_like( $value ) . "%";
                    break;
                case "between":
                    // Same-format strings (e.g. UTC "Y-m-d H:i:s"): value <= answer <= to.
                    $test  = "m.value >= %s AND m.value <= %s";
                    $bound = [ $value, (string) ( $filter["to"] ?? $value ) ];
                    break;
                default:
                    $test  = "m.value = %s";
                    $bound = $value;
            }

            $where[]  = "EXISTS ( SELECT 1 FROM {$meta_table} m WHERE m.entry_id = e.id AND m.field_id = %s AND {$test} )";
            $params[] = $field_id;
            foreach ( (array) $bound as $b ) {
                $params[] = $b;
            }
        }

        return [ implode( " AND ", $where ), $params ];
    }

    /**
     * LIKE patterns for the keyword search, forgiving the spellings a reader sees as one.
     *
     * The column collation already ignores case and Latin accents, but not:
     * - Persian ی/ک against Arabic ي/ك/ى, which Arabic keyboards type for the same
     *   word ("علی" did not find "علي");
     * - Turkish dotless ı, which is its own letter to MySQL, so the natural lowercase
     *   "ışık" did not find "Işık". When the search has ı or İ, any i matches.
     * Those letters become the single-character wildcard. Digits typed in Persian,
     * Bengali or Thai are searched as 0-9 too, since phone numbers are stored that way.
     *
     * Turkish all-caps ("IŞIK" for "Işık") has no ı to give it away, so ş/ğ (or a
     * Turkish site language) switch the i-wildcard on as well. The Persian zero-width
     * non-joiner (U+200C, "می‌خواهم") is invisible and often left out when typing, so
     * it is dropped from the search here and from the stored text by search_column().
     *
     * @return string[]
     */
    public static function search_patterns( string $search ): array {
        global $wpdb;
        $one = static function ( string $term ) use ( $wpdb ): string {
            $term    = str_replace( self::ZWNJ, "", $term );
            $turkish = self::turkish_search( $term );
            $out     = "";
            foreach ( preg_split( "//u", $term, -1, PREG_SPLIT_NO_EMPTY ) as $ch ) {
                if ( preg_match( "/[\x{064A}\x{06CC}\x{0649}\x{0643}\x{06A9}]/u", $ch ) || ( $turkish && preg_match( "/[\x{0131}\x{0130}Ii]/u", $ch ) ) ) {
                    $out .= "_";
                } else {
                    $out .= $wpdb->esc_like( $ch );
                }
            }
            return "%" . $out . "%";
        };
        $patterns = [ $one( $search ) ];
        // Answers saved by earlier versions can be decomposed (NFD, a macOS paste);
        // new ones are stored composed. The decomposed spelling of an accented
        // search finds those old rows too. Plain ASCII never gets here twice.
        if ( class_exists( "\\Normalizer" ) && preg_match( "/[^\x00-\x7F]/", $search ) ) {
            $nfd = \Normalizer::normalize( $search, \Normalizer::FORM_D );
            if ( false !== $nfd && $nfd !== $search ) {
                $patterns[] = $one( $nfd );
            }
        }
        $ascii    = \TrinityForms\Fields\Field_Base::ascii_digits( $search );
        if ( $ascii !== $search ) {
            $patterns[] = $one( $ascii );
        }
        return $patterns;
    }

    /** The Persian zero-width non-joiner. */
    private const ZWNJ = "\u{200C}";

    /** Does this search want Turkish i/ı/İ forgiveness? */
    private static function turkish_search( string $term ): bool {
        if ( preg_match( "/[\x{0131}\x{0130}\x{015E}\x{015F}\x{011E}\x{011F}]/u", $term ) ) {
            return true;
        }
        return 0 === strpos( (string) get_locale(), "tr" ) && false !== stripos( $term, "i" );
    }

    /**
     * The column to run search_patterns() against: the column itself, or, for a
     * search in Arabic script, the column with its zero-width non-joiners removed,
     * so "میخواهم" finds "می‌خواهم" and the other way round. Only those searches
     * pay for the REPLACE(); everything else compares the column as before.
     */
    public static function search_column( string $column, string $search ): string {
        if ( ! preg_match( "/[\x{0600}-\x{06FF}\x{200C}]/u", $search ) ) {
            return $column;
        }
        return "REPLACE({$column}, _utf8mb4 0xE2808C, '')";
    }

    /**
     * Fetch a page of entries plus the total for those same filters.
     *
     * @param array<string,mixed> $args
     * @return array{rows:array<int,object>,total:int}
     */
    public static function query( array $args ): array {
        global $wpdb;

        [ $where, $params ] = self::build_where( $args );
        $table = self::table();

        $per_page = max( 1, min( 500, (int) ( $args["per_page"] ?? 25 ) ) );
        $paged    = max( 1, (int) ( $args["paged"] ?? 1 ) );
        $offset   = ( $paged - 1 ) * $per_page;

        // Whitelist: these go into the SQL string unquoted, so they can never come
        // from the request unfiltered. "field" is the odd one out — it means "sort
        // by an answer", which is resolved into a join below.
        $allowed_orderby = [ "submitted_at", "id", "status", "payment_status", "field" ];
        $orderby = in_array( (string) ( $args["orderby"] ?? "" ), $allowed_orderby, true )
            ? (string) $args["orderby"]
            : "submitted_at";
        $order = strtoupper( (string) ( $args["order"] ?? "DESC" ) ) === "ASC" ? "ASC" : "DESC";

        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $count_sql = "SELECT COUNT(*) FROM {$table} e WHERE {$where}";
        $total = (int) ( $params
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
            ? $wpdb->get_var( $wpdb->prepare( $count_sql, ...$params ) )
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
            : $wpdb->get_var( $count_sql ) );

        // Sorting by an answer rather than by a column on the entries table. The
        // value lives in the EAV meta table, so it is reached with a LEFT JOIN —
        // left, not inner, so entries that never answered that field still appear
        // rather than silently vanishing out of a sorted list.
        $join        = "";
        $order_sql   = "e.{$orderby} {$order}";
        $sort_params = [];

        if ( "field" === $orderby ) {
            $sort_field = (string) ( $args["sort_field"] ?? "" );
            if ( "" === $sort_field ) {
                $order_sql = "e.submitted_at {$order}";
            } else {
                $meta_table  = self::meta_table();
                $join        = " LEFT JOIN {$meta_table} sortm ON sortm.entry_id = e.id AND sortm.field_id = %s";
                // Numeric-aware: on a quantity or price field a plain string sort
                // puts "10" before "9".
                $order_sql   = "( sortm.value + 0 ) {$order}, sortm.value {$order}";
                $sort_params = [ $sort_field ];
            }
        }

        // The join's placeholder appears before the WHERE placeholders in the SQL
        // string, so its value has to come first in the argument list too.
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $rows_sql = "SELECT e.* FROM {$table} e{$join} WHERE {$where} ORDER BY {$order_sql}, e.id {$order} LIMIT %d OFFSET %d";
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $rows_sql is built above from the prefixed table, build_where()'s placeholder clauses and whitelisted ORDER BY parts; every value goes through prepare().
        $rows = $wpdb->get_results( $wpdb->prepare( $rows_sql, ...array_merge( $sort_params, $params, [ $per_page, $offset ] ) ) );

        return [ "rows" => (array) $rows, "total" => $total ];
    }

    /**
     * Every entry id matching a set of filters, unpaginated.
     *
     * For exports, which must cover the whole filtered set rather than the page you
     * happen to be looking at. Ids only — the caller fetches the rows it needs in
     * chunks, so a 50k-entry export never materialises 50k full rows at once.
     *
     * @param array<string,mixed> $args
     * @return array<int,int>
     */
    public static function ids( array $args ): array {
        global $wpdb;

        [ $where, $params ] = self::build_where( $args );
        $table = self::table();

        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $sql = "SELECT e.id FROM {$table} e WHERE {$where} ORDER BY e.submitted_at DESC, e.id DESC";
        $ids = $params
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
            ? $wpdb->get_col( $wpdb->prepare( $sql, ...$params ) )
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
            : $wpdb->get_col( $sql );

        return array_map( "absint", (array) $ids );
    }

    /**
     * Counts for every filter-bar tab, for the currently selected form.
     *
     * One query per tab would be six; instead this is two — one grouped by status
     * and one for the two flag views.
     *
     * @return array<string,int>
     */
    public static function counts( int $form_id = 0 ): array {
        global $wpdb;

        $table  = self::table();
        $where  = $form_id > 0 ? "WHERE form_id = %d" : "";
        $params = $form_id > 0 ? [ $form_id ] : [];

        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $sql = "SELECT status, COUNT(*) AS n FROM {$table} {$where} GROUP BY status";
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
        $by_status = $params ? $wpdb->get_results( $wpdb->prepare( $sql, ...$params ) ) : $wpdb->get_results( $sql );

        $counts = [ "all" => 0, "unread" => 0, "starred" => 0, "spam" => 0, "trash" => 0 ];
        foreach ( (array) $by_status as $row ) {
            $status = (string) $row->status;
            $n      = (int) $row->n;
            if ( ! in_array( $status, [ "all", "unread", "starred" ], true ) ) {
                $counts[ $status ] = $n;
            }
            if ( ! in_array( $status, self::HIDDEN_FROM_ALL, true ) ) {
                $counts["all"] += $n;
            }
        }

        $flag_where = $form_id > 0 ? "WHERE form_id = %d AND" : "WHERE";
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $flag_sql = "SELECT
                SUM(CASE WHEN is_read = 0 THEN 1 ELSE 0 END) AS unread,
                SUM(CASE WHEN is_starred = 1 THEN 1 ELSE 0 END) AS starred
            FROM {$table} {$flag_where} status NOT IN (" . self::hidden_sql() . ")";
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
        $flags = $params ? $wpdb->get_row( $wpdb->prepare( $flag_sql, ...$params ) ) : $wpdb->get_row( $flag_sql );

        $counts["unread"]  = (int) ( $flags->unread  ?? 0 );
        $counts["starred"] = (int) ( $flags->starred ?? 0 );

        return $counts;
    }

    /** @return array<string,mixed>|null */
    public static function get( int $id ): ?array {
        global $wpdb;
        $table = self::table();
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ), ARRAY_A );
        return $row ?: null;
    }

    /**
     * The neighbouring entry ids under the same filters, for prev/next navigation.
     *
     * @param array<string,mixed> $args The same filter args the list view used.
     * @return array{prev:int,next:int}
     */
    public static function neighbours( int $id, array $args ): array {
        global $wpdb;

        [ $where, $params ] = self::build_where( $args );
        $table = self::table();

        $entry = self::get( $id );
        if ( ! $entry ) {
            return [ "prev" => 0, "next" => 0 ];
        }
        $at = (string) $entry["submitted_at"];

        // "Next" means further down the default DESC list, i.e. older.
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $next_sql = "SELECT e.id FROM {$table} e WHERE {$where} AND (e.submitted_at < %s OR (e.submitted_at = %s AND e.id < %d)) ORDER BY e.submitted_at DESC, e.id DESC LIMIT 1";
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
        $next = (int) $wpdb->get_var( $wpdb->prepare( $next_sql, ...array_merge( $params, [ $at, $at, $id ] ) ) );

        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $prev_sql = "SELECT e.id FROM {$table} e WHERE {$where} AND (e.submitted_at > %s OR (e.submitted_at = %s AND e.id > %d)) ORDER BY e.submitted_at ASC, e.id ASC LIMIT 1";
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
        $prev = (int) $wpdb->get_var( $wpdb->prepare( $prev_sql, ...array_merge( $params, [ $at, $at, $id ] ) ) );

        return [ "prev" => $prev, "next" => $next ];
    }

    /**
     * Set a boolean flag on a set of entries.
     *
     * @param array<int,int> $ids
     */
    private static function set_flag( array $ids, string $column, bool $on ): int {
        global $wpdb;

        $ids = array_values( array_filter( array_map( "absint", $ids ) ) );
        if ( ! $ids || ! in_array( $column, [ "is_read", "is_starred" ], true ) ) {
            return 0;
        }

        $table  = self::table();
        $holds  = implode( ",", array_fill( 0, count( $ids ), "%d" ) );
        $value  = $on ? 1 : 0;
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $sql    = "UPDATE {$table} SET {$column} = %d WHERE id IN ({$holds})";
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
        $n = (int) $wpdb->query( $wpdb->prepare( $sql, ...array_merge( [ $value ], $ids ) ) );
        do_action( "trinity_forms_entry_flag_changed", $ids, $column, $on );
        return $n;
    }

    /** @param array<int,int> $ids */
    public static function set_read( array $ids, bool $read = true ): int {
        return self::set_flag( $ids, "is_read", $read );
    }

    /** @param array<int,int> $ids */
    public static function set_starred( array $ids, bool $starred = true ): int {
        return self::set_flag( $ids, "is_starred", $starred );
    }

    /**
     * Move entries to a status. Trashing stamps trashed_at so the cron can age them
     * out; restoring clears it.
     *
     * @param array<int,int> $ids
     */
    public static function set_status( array $ids, string $status ): int {
        global $wpdb;

        $ids = array_values( array_filter( array_map( "absint", $ids ) ) );
        if ( ! $ids ) {
            return 0;
        }

        if ( ! in_array( $status, self::statuses(), true ) ) {
            return 0;
        }

        $table = self::table();
        $holds = implode( ",", array_fill( 0, count( $ids ), "%d" ) );

        if ( "trash" === $status ) {
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            $sql    = "UPDATE {$table} SET status = %s, trashed_at = %s WHERE id IN ({$holds})";
            $head   = [ $status, Dates::now() ];
        } else {
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            $sql    = "UPDATE {$table} SET status = %s, trashed_at = NULL WHERE id IN ({$holds})";
            $head   = [ $status ];
        }

        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
        $n = (int) $wpdb->query( $wpdb->prepare( $sql, ...array_merge( $head, $ids ) ) );

        foreach ( $ids as $id ) {
            do_action( "trinity_forms_entry_status_changed", $id, $status );
        }
        return $n;
    }

    /**
     * Permanently delete entries and everything hanging off them.
     *
     * The entry_meta FK is ON DELETE CASCADE where the host allowed it, but some
     * shared hosts deny the REFERENCES privilege (see Activator), so the child rows
     * are deleted explicitly rather than assumed.
     *
     * @param array<int,int> $ids
     */
    public static function delete( array $ids ): int {
        global $wpdb;

        $ids = array_values( array_filter( array_map( "absint", $ids ) ) );
        if ( ! $ids ) {
            return 0;
        }

        $prefix  = $wpdb->prefix . "trinity_forms_";
        $holds   = implode( ",", array_fill( 0, count( $ids ), "%d" ) );
        $deleted = 0;

        foreach ( $ids as $id ) {
            // Lets Pro clean up uploaded files and any external record before the
            // rows vanish — after the delete there is nothing left to look up.
            do_action( "trinity_forms_before_entry_delete", $id );
        }

        // NOT the files table: Submission_Pipeline::cleanup_entry_files() listens on
        // trinity_forms_entry_deleted and needs those rows to know which files to
        // unlink from disk — it deletes them itself afterwards. Clearing them here
        // would silently orphan every upload.
        foreach ( [ "entry_meta", "entry_notes" ] as $child ) {
            $child_table = $prefix . $child;
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
            $wpdb->query( $wpdb->prepare( "DELETE FROM {$child_table} WHERE entry_id IN ({$holds})", ...$ids ) );
        }

        $table = self::table();
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
        $deleted = (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE id IN ({$holds})", ...$ids ) );

        foreach ( $ids as $id ) {
            do_action( "trinity_forms_entry_deleted", $id );
        }
        return $deleted;
    }

    /**
     * Delete trashed entries older than $days. Called from the daily cron alongside
     * the per-form retention sweep.
     */
    public static function purge_trash( int $days ): int {
        global $wpdb;

        if ( $days < 1 ) {
            return 0;
        }

        $table  = self::table();
        // trashed_at is UTC, so the cutoff is too.
        $cutoff = Dates::cutoff( $days * DAY_IN_SECONDS );
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $sql = "SELECT id FROM {$table} WHERE status = 'trash' AND trashed_at IS NOT NULL AND trashed_at < %s LIMIT 500";
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        $ids = $wpdb->get_col( $wpdb->prepare( $sql, $cutoff ) );

        return $ids ? self::delete( array_map( "absint", $ids ) ) : 0;
    }

    /**
     * Neutralize a cell that a spreadsheet would otherwise execute (§15.2).
     *
     * A value opening with = + - @ is a formula to Excel/Sheets, which is how a
     * submitted "=cmd|..." becomes code execution on whoever opens the export.
     * A tab or carriage return first counts too (OWASP CSV injection): some
     * spreadsheets drop it and read what follows as a formula.
     */
    public static function csv_safe( string $v ): string {
        return "" !== $v && in_array( $v[0], [ "=", "+", "-", "@", "\t", "\r" ], true ) ? "'" . $v : $v;
    }

    /** UTF-8 byte order mark that starts every CSV the plugin writes. */
    public const CSV_BOM = "\xEF\xBB\xBF";

    /**
     * Build a CSV for a set of entry ids.
     *
     * Lives here rather than in the REST controller because two callers need it —
     * the export endpoint and the entries screen's "export selected" bulk action —
     * and the second one arrived after the first had already grown an N+1 query.
     *
     * @param array<int,int> $ids
     */
    /** The entry columns every export can include, before the answers. */
    public const EXPORT_BASE = [ "id", "submitted_at", "status" ];

    /**
     * Headers for the entry columns, in the site language: the export panel's
     * names, not the column keys (QA 3 Nov: "id" and "submitted_at" sat raw
     * next to translated field labels). The date says its time zone, because a
     * spreadsheet cell does not: the value is site time (Settings > General).
     *
     * @param bool $with_zone Add the site time zone to the date header.
     * @return array<string,string> key => header
     */
    public static function base_headers( bool $with_zone = false ): array {
        $date = __( "Date submitted", "trinity-forms" );
        if ( $with_zone ) {
            $date .= " (" . wp_timezone_string() . ")";
        }
        return [
            "id"           => __( "Entry ID", "trinity-forms" ),
            "submitted_at" => $date,
            "status"       => __( "Status", "trinity-forms" ),
        ];
    }

    /**
     * The columns an export of these entries can have, in their natural order:
     * key => header. Keys are EXPORT_BASE plus field ids.
     *
     * @param array<int,int> $ids
     * @return array<string,string>
     */
    public static function export_columns( array $ids ): array {
        global $wpdb;

        $ids        = array_values( array_filter( array_map( "absint", $ids ) ) );
        $meta_table = self::meta_table();
        $field_ids  = [];
        $col_order  = [];
        $col_forms  = [];

        // Ordered by first appearance (MIN(id)) — the order the pipeline wrote the
        // fields, i.e. the order they appear on the form. A bare SELECT DISTINCT
        // leaves column order to the storage engine, so the same export could come
        // out with its columns shuffled between runs.
        foreach ( array_chunk( $ids, 500 ) as $chunk ) {
            $holds = implode( ",", array_fill( 0, count( $chunk ), "%d" ) );
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
            $cols = $wpdb->get_results( $wpdb->prepare(
                "SELECT m.field_id, MIN(m.field_label) AS field_label, MIN(m.id) AS first_seen, GROUP_CONCAT(DISTINCT e.form_id) AS form_ids
                   FROM %i m
                   JOIN %i e ON e.id = m.entry_id
                  WHERE m.entry_id IN ({$holds})
               GROUP BY m.field_id
               ORDER BY first_seen ASC",
                $meta_table,
                self::table(),
                ...$chunk
            ), ARRAY_A );
            foreach ( (array) $cols as $c ) {
                $fid = $c["field_id"];
                $tf_quiz_labels = [
                    Scoring::SCORE_META   => __( "Quiz score", "trinity-forms" ),
                    Scoring::MAX_META     => __( "Highest possible quiz score", "trinity-forms" ),
                    Scoring::CORRECT_META => __( "Correct answers", "trinity-forms" ),
                    Scoring::WRONG_META   => __( "Wrong answers", "trinity-forms" ),
                    Scoring::BLANK_META   => __( "Unanswered", "trinity-forms" ),
                    Scoring::SECONDS_META => __( "Time taken (seconds)", "trinity-forms" ),
                    Scoring::LATE_META    => __( "Sent after the time limit", "trinity-forms" ),
                ];
                $tf_quiz_col = isset( $tf_quiz_labels[ (string) $fid ] );
                if ( self::is_internal_field( (string) $fid ) && ! Campaign::is_campaign_field( (string) $fid ) && ! $tf_quiz_col ) {
                    continue;
                }
                if ( $tf_quiz_col ) {
                    // A quiz's result belongs in the export, as numbers a sheet can sort.
                    $c["field_label"] = $tf_quiz_labels[ (string) $fid ];
                }
                if ( Campaign::is_campaign_field( (string) $fid ) ) {
                    // utm_source etc. under a stable header, whatever language wrote it.
                    $c["field_label"] = Campaign::label( (string) $fid );
                }
                foreach ( explode( ",", (string) ( $c["form_ids"] ?? "" ) ) as $tf_form_of_col ) {
                    if ( (int) $tf_form_of_col > 0 ) {
                        $col_forms[ $fid ][ (int) $tf_form_of_col ] = true;
                    }
                }
                if ( ! isset( $field_ids[ $fid ] ) ) {
                    $field_ids[ $fid ] = $c["field_label"];
                    $col_order[ $fid ] = (int) $c["first_seen"];
                } else {
                    $col_order[ $fid ] = min( $col_order[ $fid ], (int) $c["first_seen"] );
                }
            }
        }
        asort( $col_order );
        $ordered_labels = [];
        foreach ( array_keys( $col_order ) as $fid ) {
            $ordered_labels[ $fid ] = $field_ids[ $fid ];
        }
        $base   = self::base_headers( true );
        $fields = self::unique_headers( $ordered_labels, $col_forms );
        // A field called "Status" (or "Estado" on a Spanish site) next to the
        // entry's own Status column: tell them apart by the field id.
        foreach ( $fields as $fid => $label ) {
            if ( in_array( $label, $base, true ) || __( "IP address", "trinity-forms" ) === $label ) {
                $fields[ $fid ] = $label . " [" . $fid . "]";
            }
        }
        $out = $base + $fields;
        // Optional, only asked for by name (never in the default export), and only
        // offered when one of these entries still holds an address (TF-34).
        if ( $ids ) {
            foreach ( array_chunk( $ids, 500 ) as $chunk ) {
                $holds = implode( ",", array_fill( 0, count( $chunk ), "%d" ) );
                // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
                if ( $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM %i WHERE id IN ({$holds}) AND ip_address IS NOT NULL LIMIT 1", self::table(), ...$chunk ) ) ) {
                    $out[ Ip_Privacy::COLUMN ] = __( "IP address", "trinity-forms" );
                    break;
                }
            }
        }
        return $out;
    }

    /**
     * Header and rows for an export, as plain values (nothing escaped).
     *
     * @param array<int,int>          $ids
     * @param array<int,string>|null  $columns Keys to include, in this order. Null
     *                                         or nothing valid: every column.
     * @param array<string,string>|null $exact  Field id => header: exactly these
     *                                         columns, in this order, under these
     *                                         headers, never falling back to every
     *                                         column (a View's download). $columns
     *                                         is ignored when this is given.
     * @return array{header:array<int,string>,rows:array<int,array<int,string>>}
     */
    public static function export_table( array $ids, ?array $columns = null, ?array $exact = null ): array {
        global $wpdb;

        $ids       = array_values( array_filter( array_map( "absint", $ids ) ) );
        $available = null === $exact ? self::export_columns( $ids ) : [];
        $chosen    = [];
        foreach ( (array) $columns as $key ) {
            $key = (string) $key;
            if ( isset( $available[ $key ] ) && ! isset( $chosen[ $key ] ) ) {
                $chosen[ $key ] = $available[ $key ];
            }
        }
        if ( null !== $exact ) {
            $chosen = [];
            foreach ( $exact as $key => $label ) {
                $chosen[ (string) $key ] = (string) $label;
            }
        } elseif ( ! $chosen ) {
            $chosen = $available;
            unset( $chosen[ Ip_Privacy::COLUMN ] );
        }

        $meta_table    = self::meta_table();
        $entries_table = self::table();
        $labels        = [];
        $out           = [];
        foreach ( array_chunk( $ids, 200 ) as $chunk ) {
            $holds = implode( ",", array_fill( 0, count( $chunk ), "%d" ) );

            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
            $entry_rows = $wpdb->get_results( $wpdb->prepare(
                "SELECT id, submitted_at, status, ip_address FROM {$entries_table} WHERE id IN ({$holds}) ORDER BY submitted_at DESC, id DESC",
                ...$chunk
            ), ARRAY_A );

            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
            $meta_rows = $wpdb->get_results( $wpdb->prepare(
                "SELECT e.form_id, m.entry_id, m.field_id, m.field_type, m.value FROM {$meta_table} m JOIN {$entries_table} e ON e.id = m.entry_id WHERE m.entry_id IN ({$holds})",
                ...$chunk
            ), ARRAY_A );

            // Export what the visitor chose ("Gold", "Yes"), not what is stored
            // ("gold", "1", ["a"]) — the same reading the entry screen gives.
            $by_entry = [];
            foreach ( (array) $meta_rows as $m ) {
                if ( ! isset( $chosen[ $m["field_id"] ] ) ) {
                    continue;
                }
                $form_id = (int) $m["form_id"];
                if ( ! isset( $labels[ $form_id ] ) ) {
                    $labels[ $form_id ] = Form_Manager::choice_labels( $form_id );
                }
                // A country stays the stored English name in a spreadsheet: it is
                // a key people filter and join on, the same on every site.
                $by_entry[ (int) $m["entry_id"] ][ $m["field_id"] ] = self::display_value(
                    (string) $m["field_type"],
                    $m["value"],
                    "country" === (string) $m["field_type"] ? [] : ( $labels[ $form_id ][ $m["field_id"] ] ?? [] )
                );
                // A total, a price and a calculation stay plain numbers a
                // spreadsheet can add up.
                if ( in_array( (string) $m["field_type"], [ "total", "payment", "calculation" ], true ) ) {
                    $by_entry[ (int) $m["entry_id"] ][ $m["field_id"] ] = (string) $m["value"];
                }
                // A signature is a picture: a cell says it was signed and where to
                // see it, never the picture's base64 text.
                if ( "signature" === (string) $m["field_type"] && preg_match( self::SIGNATURE_DATA, trim( (string) $m["value"] ) ) ) {
                    $by_entry[ (int) $m["entry_id"] ][ $m["field_id"] ] = sprintf(
                        /* translators: %s: link to the entry in wp-admin. */
                        __( "Signed (see %s)", "trinity-forms" ),
                        admin_url( "edit.php?post_type=trinity_forms_form&page=trinity-forms-entries&entry=" . (int) $m["entry_id"] )
                    );
                }
            }

            foreach ( (array) $entry_rows as $r ) {
                // Site time (Settings > General), as the header says; stored as UTC.
                // Status as the entry screen names it, in the site language ("Spam", "Completado").
                $base   = [ "id" => (string) $r["id"], "submitted_at" => Dates::to_site( $r["submitted_at"] ), "status" => self::status_label( (string) $r["status"] ) ];
                $values = $by_entry[ (int) $r["id"] ] ?? [];
                $values[ Ip_Privacy::COLUMN ] = Ip_Privacy::readable( $r["ip_address"] ?? null );
                $row    = [];
                foreach ( array_keys( $chosen ) as $key ) {
                    // In an exact export every key is a field, even one called "status".
                    $row[] = null === $exact && isset( $base[ $key ] ) && in_array( $key, self::EXPORT_BASE, true )
                        ? $base[ $key ]
                        : (string) ( $values[ $key ] ?? "" );
                }
                $out[] = $row;
            }
        }

        return [ "header" => array_values( $chosen ), "rows" => $out ];
    }

    /**
     * Build a CSV for a set of entry ids.
     *
     * Lives here rather than in the REST controller because two callers need it —
     * the export endpoint and the entries screen's "export selected" bulk action —
     * and the second one arrived after the first had already grown an N+1 query.
     *
     * @param array<int,int>         $ids
     * @param array<int,string>|null    $columns See export_table().
     * @param array<string,string>|null $exact   See export_table().
     */
    public static function to_csv( array $ids, ?array $columns = null, ?array $exact = null ): string {
        $table = self::export_table( $ids, $columns, $exact );

        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- php://temp is an in-memory stream used to assemble the CSV; not a filesystem write (WP_Filesystem has no streaming API).
        $fp = fopen( "php://temp", "w+" );
        fputcsv( $fp, array_map( [ self::class, "csv_safe" ], $table["header"] ), ",", '"', "" );
        foreach ( $table["rows"] as $row ) {
            fputcsv( $fp, array_map( [ self::class, "csv_safe" ], $row ), ",", '"', "" );
        }

        rewind( $fp );
        // UTF-8 byte order mark first: without it Excel on Windows reads the file
        // as the local code page and shows Korean, Arabic or emoji as mojibake.
        $csv = self::CSV_BOM . (string) stream_get_contents( $fp );
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- closing the in-memory php://temp stream opened above.
        fclose( $fp );

        return $csv;
    }

    /**
     * The same export as an Excel workbook (.xlsx), or "" when the server has no
     * ZipArchive. Cells are text, so nothing in an answer can run as a formula and
     * leading zeros stay; no byte order mark is needed (xlsx is always UTF-8).
     *
     * @param array<int,int>         $ids
     * @param array<int,string>|null $columns See export_table().
     */
    public static function to_xlsx( array $ids, ?array $columns = null ): string {
        $table = self::export_table( $ids, $columns );
        // The export runs over REST, where wp-admin's file helpers are not loaded.
        if ( ! function_exists( "wp_tempnam" ) ) {
            require_once ABSPATH . "wp-admin/includes/file.php";
        }
        $path  = wp_tempnam( "trinity-forms-export.xlsx" );
        if ( ! $path || ! Xlsx_Writer::write( $path, $table["header"], $table["rows"], __( "Entries", "trinity-forms" ) ) ) {
            if ( $path ) {
                wp_delete_file( $path );
            }
            return "";
        }
        $bytes = (string) file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reading back our own temp file.
        wp_delete_file( $path );
        return $bytes;
    }

    /** Stream an .xlsx download and stop. */
    public static function send_xlsx( string $bytes, string $filename = "trinity-forms-submissions.xlsx" ): void {
        if ( ! headers_sent() ) {
            nocache_headers();
            header( "Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet" );
            header( 'Content-Disposition: attachment; filename="' . $filename . '"' );
            header( "Content-Length: " . strlen( $bytes ) );
            header( "X-Content-Type-Options: nosniff" );
        }
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- binary file download.
        echo $bytes;
        exit;
    }

    /**
     * Send an export in the chosen format ("xlsx" or CSV), with the chosen columns.
     * Falls back to CSV where the server cannot build a workbook.
     *
     * @param array<int,int>         $ids
     * @param array<int,string>|null $columns
     */
    public static function send_export( array $ids, string $format, ?array $columns, string $basename = "trinity-forms-submissions" ): void {
        if ( "xlsx" === $format ) {
            $bytes = self::to_xlsx( $ids, $columns );
            if ( "" !== $bytes ) {
                self::send_xlsx( $bytes, $basename . ".xlsx" );
            }
        }
        self::send_csv( self::to_csv( $ids, $columns ), $basename . ".csv" );
    }

    /**
     * Stream a CSV to the browser as a download and stop.
     *
     * Emitted directly rather than returned through the REST server, whose JSON
     * serializer ignores the text/csv header and would wrap the whole file in
     * quotes — turning it into an unopenable single-cell "CSV".
     */
    public static function send_csv( string $csv, string $filename = "trinity-forms-submissions.csv" ): void {
        if ( ! headers_sent() ) {
            nocache_headers();
            header( "Content-Type: text/csv; charset=UTF-8" );
            header( 'Content-Disposition: attachment; filename="' . $filename . '"' );
            header( "Content-Length: " . strlen( $csv ) );
            header( "X-Content-Type-Options: nosniff" );
        }
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- raw text/csv download body; cells are neutralized by csv_safe() and HTML-escaping would corrupt the file.
        echo $csv;
        exit;
    }

    /**
     * Field types an admin may not hand-edit.
     *
     * Payment values are the gateway's record of what was actually charged, and a
     * signature is someone's mark — letting either be retyped in a text box would
     * make the entry a worse record than before it was edited. Filterable so
     * premium field types can opt out too.
     *
     * @return array<int,string>
     */
    /**
     * One stored answer as a person should read it.
     *
     * Every reader of entry meta (entry screen, print, CSV, GDPR export, {all_fields},
     * PDF, Views) used to decode it separately, and each got a different subset
     * right: the CSV showed "goldgold" and ["a"], consent read "1", and a file upload
     * printed its JSON including the server's absolute path. One formatter now.
     *
     * @param string               $type  The stored field_type.
     * @param mixed                $raw   The stored value (string, possibly JSON).
     * @param array<string,string> $map   Choice value => label for this field.
     * @param bool                 $html  HTML output (links, formatted rich text) or plain text.
     */
    /** A repeater answer: a non-empty list whose items are themselves arrays. */
    private static function is_row_list( array $value ): bool {
        if ( ! $value || array_keys( $value ) !== range( 0, count( $value ) - 1 ) ) {
            return false;
        }
        foreach ( $value as $row ) {
            if ( ! is_array( $row ) ) {
                return false;
            }
        }
        return true;
    }

    /**
     * Make CSV header labels unique. An export across several forms can hold two
     * different fields that are both called "Message"; a spreadsheet cannot tell
     * those columns apart, so a repeated label gets its form's title after it (and
     * the field id when even that is not enough).
     *
     * @param array<string,string>           $labels    field_id => label, in column order.
     * @param array<string,array<int,bool>>  $col_forms field_id => form ids it appears in.
     * @return array<string,string>
     */
    public static function unique_headers( array $labels, array $col_forms = [] ): array {
        $seen = array_count_values( array_map( "strval", $labels ) );
        $out  = [];
        foreach ( $labels as $fid => $label ) {
            $label = (string) $label;
            if ( ( $seen[ $label ] ?? 0 ) > 1 ) {
                $titles = [];
                foreach ( array_keys( $col_forms[ $fid ] ?? [] ) as $form_id ) {
                    $title = get_the_title( (int) $form_id );
                    $titles[] = "" !== $title ? $title : "#" . (int) $form_id;
                }
                if ( $titles ) {
                    $label .= " (" . implode( ", ", $titles ) . ")";
                }
            }
            $out[ $fid ] = $label;
        }
        // Still clashing (same label twice inside one form): fall back to the id.
        $again = array_count_values( $out );
        foreach ( $out as $fid => $label ) {
            if ( $again[ $label ] > 1 ) {
                $out[ $fid ] = $label . " [" . $fid . "]";
            }
        }
        return $out;
    }

    /**
     * Is this answer a left-to-right value (URL, email, phone, IP)?
     *
     * On an Arabic or Hebrew site such a value sat in a right-to-left line and the
     * bidi algorithm moved its slashes and dots: "/contact/" read "contact//".
     */
    public static function is_ltr_value( string $type, string $value ): bool {
        $value = trim( $value );
        if ( "" === $value ) {
            return false;
        }
        if ( in_array( $type, [ "email", "website", "url", "phone" ], true ) ) {
            return true;
        }
        return (bool) preg_match( '#^(https?://|www\.|/)\S*$#i', $value )
            || false !== is_email( $value )
            || false !== filter_var( $value, FILTER_VALIDATE_IP );
    }

    /**
     * Isolate already-escaped HTML as left-to-right. <bdi> on admin screens;
     * $tag "span" for mail, where <bdi> is not reliably kept.
     */
    public static function ltr( string $escaped_html, string $tag = "bdi" ): string {
        $tag = "span" === $tag ? "span" : "bdi";
        return "<{$tag} dir=\"ltr\">" . $escaped_html . "</{$tag}>";
    }

    /**
     * A file answer as a list of { filename, url } items, whatever shape it was
     * stored in: our own upload record, a list of them, or one or more plain
     * addresses (what importers kept from the other plugin).
     *
     * @param mixed $value
     * @return array<int,array<string,mixed>>
     */
    public static function file_items( $value ): array {
        if ( is_string( $value ) ) {
            $decoded = json_decode( $value, true );
            if ( is_array( $decoded ) ) {
                $value = $decoded;
            } else {
                $value = (array) preg_split( '/[\r\n]+|,\s*(?=https?:\/\/)/', trim( $value ) );
            }
        }
        if ( ! is_array( $value ) ) {
            return [];
        }
        if ( isset( $value["filename"] ) || isset( $value["url"] ) || isset( $value["file_url"] ) ) {
            $value = [ $value ];
        }
        $out = [];
        foreach ( $value as $item ) {
            if ( is_string( $item ) ) {
                $item = [ "url" => trim( $item ) ];
            }
            if ( ! is_array( $item ) ) {
                continue;
            }
            $url = trim( (string) ( $item["url"] ?? ( $item["file_url"] ?? "" ) ) );
            if ( is_array( $item["file_url"] ?? null ) ) {
                $url = "";
            }
            $name = (string) ( $item["filename"] ?? ( $item["name"] ?? "" ) );
            if ( "" === $name && "" !== $url ) {
                $name = rawurldecode( wp_basename( (string) wp_parse_url( $url, PHP_URL_PATH ) ) );
            }
            if ( "" === $name ) {
                continue;
            }
            $item["filename"] = $name;
            $item["url"]      = $url;
            unset( $item["file_url"] );
            $out[] = $item;
        }
        return $out;
    }

    /**
     * A Price (payment field) as money in its currency, a Calculation in the
     * site's number format with its own prefix and suffix. Null for anything
     * else, or an answer that is not a number.
     *
     * @param mixed               $value
     * @param array<string,mixed> $field
     */
    public static function amount_text( string $type, $value, array $field = [] ): ?string {
        if ( ! in_array( $type, [ "payment", "calculation" ], true ) || ! is_scalar( $value ) || ! is_numeric( trim( (string) $value ) ) ) {
            return null;
        }
        $number = (float) trim( (string) $value );
        if ( "payment" === $type ) {
            return Fields\Field_Pricing_Base::money( $number, (string) ( $field["currency"] ?? "" ) );
        }
        if ( isset( $field["decimals"] ) && "" !== (string) $field["decimals"] ) {
            $decimals = max( 0, min( 10, (int) $field["decimals"] ) );
        } else {
            $plain    = trim( (string) $value );
            $dot      = strpos( $plain, "." );
            $decimals = false === $dot ? 0 : min( 10, strlen( substr( $plain, $dot + 1 ) ) );
        }
        return (string) ( $field["prefix"] ?? "" ) . number_format_i18n( $number, $decimals ) . (string) ( $field["suffix"] ?? "" );
    }

    /** A drawn signature as the Signature field stores it. */
    public const SIGNATURE_DATA = '#^data:image/(png|jpe?g);base64,[A-Za-z0-9+/=]+$#';

    /**
     * A signature answer. It is stored as a PNG data URL, which printed as
     * thousands of characters of base64 on the entry screen, in Print, the PDF
     * and the emails. HTML shows the drawing; text says "Signed" (a spreadsheet
     * or a plain-text reading has no use for the picture's bytes). An address
     * (a signature file kept by an importer) stays a link.
     */
    public static function signature_display( string $value, bool $html ): string {
        $value = trim( $value );
        if ( "" === $value ) {
            return "";
        }
        if ( preg_match( self::SIGNATURE_DATA, $value ) ) {
            if ( ! $html ) {
                return __( "Signed", "trinity-forms" );
            }
            // esc_url() drops data: addresses; the pattern above allows only
            // base64 characters, and esc_attr() covers the rest.
            return '<img class="trinity-forms-signature-image" src="' . esc_attr( $value ) . '" alt="' . esc_attr__( "Signature", "trinity-forms" ) . '" width="300" style="max-width:100%;height:auto;border:1px solid #dcdcde;background:#fff;" />';
        }
        if ( preg_match( '#^https?://#i', $value ) ) {
            return $html ? '<a href="' . esc_url( $value ) . '" target="_blank" rel="noopener">' . esc_html__( "Signature", "trinity-forms" ) . "</a>" : $value;
        }
        return $html ? esc_html( $value ) : $value;
    }

    /**
     * @param array<string,mixed> $field The field's settings, when the caller knows
     *                                   the form (Form_Manager::display_configs()):
     *                                   a Price's currency, a Calculation's prefix,
     *                                   suffix and decimals.
     */
    public static function display_value( string $type, $raw, array $map = [], bool $html = false, array $field = [] ): string {
        // A field type with an answer shape of its own (Pro's survey fields) says
        // how it reads. Returned HTML must already be escaped.
        $pre = apply_filters( "trinity_forms_display_value", null, $type, $raw, $map, $html );
        if ( is_string( $pre ) ) {
            return $pre;
        }
        $value = $raw;
        if ( is_string( $value ) ) {
            $decoded = json_decode( $value, true );
            if ( is_array( $decoded ) ) {
                $value = $decoded;
            }
        }

        // Amounts read as amounts: "Price: 49" and "Your price: 2000" became
        // "$49.00" and "$2,000" (stored values stay plain numbers).
        $amount = self::amount_text( $type, $value, $field );
        if ( null !== $amount ) {
            return $html ? esc_html( $amount ) : $amount;
        }

        if ( "total" === $type && is_scalar( $value ) && is_numeric( (string) $value ) ) {
            $text = Fields\Field_Pricing_Base::money( (float) $value );
            return $html ? esc_html( $text ) : $text;
        }

        if ( "signature" === $type && is_scalar( $value ) ) {
            return self::signature_display( (string) $value, $html );
        }

        if ( "consent" === $type ) {
            $yes = is_array( $value ) ? ! empty( array_filter( $value ) ) : ( "" !== (string) $value && "0" !== (string) $value );
            return $yes ? __( "Yes", "trinity-forms" ) : __( "No", "trinity-forms" );
        }

        if ( "file" === $type ) {
            // Earlier imports stored the other plugin's file address as plain
            // text (one per line); those show as links too.
            $items = self::file_items( $value );
            $out   = [];
            foreach ( $items as $item ) {
                if ( ! is_array( $item ) || empty( $item["filename"] ) ) {
                    continue;
                }
                $name = (string) $item["filename"];
                $url  = (string) ( $item["url"] ?? "" );
                // Never the stored "path": that is the server's filesystem, not an answer.
                $out[] = $html && "" !== $url
                    ? '<a href="' . esc_url( $url ) . '" target="_blank" rel="noopener">' . esc_html( $name ) . "</a>"
                    : ( $html ? esc_html( $name ) : $name );
            }
            return implode( $html ? "<br>" : ", ", $out );
        }

        if ( "rich_text" === $type ) {
            $text = is_scalar( $value ) ? (string) $value : "";
            return $html ? wp_kses_post( $text ) : trim( wp_strip_all_tags( $text ) );
        }

        if ( is_array( $value ) && self::is_row_list( $value ) ) {
            $rows = [];
            foreach ( $value as $row ) {
                $cells = [];
                foreach ( (array) $row as $sub => $cell ) {
                    $cell = is_array( $cell ) ? implode( ", ", array_filter( array_map( static fn( $v ) => is_scalar( $v ) ? (string) $v : "", $cell ) ) ) : ( is_scalar( $cell ) ? (string) $cell : "" );
                    if ( "" === trim( $cell ) ) {
                        continue;
                    }
                    $cells[] = count( (array) $row ) > 1 ? ucfirst( str_replace( [ "_", "-" ], " ", (string) $sub ) ) . ": " . $cell : $cell;
                }
                if ( $cells ) {
                    $rows[] = implode( ", ", $cells );
                }
            }
            return $html ? implode( "<br>", array_map( "esc_html", $rows ) ) : implode( "; ", $rows );
        }

        if ( is_array( $value ) ) {
            $parts = array_map(
                static fn( $v ) => is_scalar( $v ) ? (string) ( $map[ (string) $v ] ?? $v ) : "",
                $value
            );
            $text = implode( Fields\Field_Base::is_list( $value ) ? ", " : " ", array_filter( $parts, static fn( $p ) => "" !== $p ) );
        } else {
            $text = (string) ( $map[ (string) $value ] ?? $value );
        }
        return $html ? nl2br( esc_html( $text ) ) : $text;
    }

    /**
     * Whether a stored value and an edited one are the same answer.
     *
     * Storage is all strings ("4"), sanitizers return ints (4), and a field left
     * blank may be missing from storage (null) or posted as "" or 0 (consent). A
     * strict comparison named every one of those as "changed" in the audit note.
     */
    public static function same_value( $old, $new ): bool {
        $norm = static function ( $v ) use ( &$norm ) {
            if ( is_array( $v ) ) {
                $v = array_map( $norm, $v );
                $v = array_filter( $v, static fn( $x ) => "" !== $x && [] !== $x );
                return $v;
            }
            if ( null === $v || false === $v ) {
                return "";
            }
            if ( true === $v ) {
                return "1";
            }
            $s = trim( (string) $v );
            return "0" === $s ? "" : $s;
        };
        return $norm( $old ) == $norm( $new ); // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- both sides normalised to strings/arrays of strings; loose == compares arrays regardless of key order.
    }

    /**
     * Whether an edit left a field exactly as it was.
     *
     * The entry editor posts every field back, drawn by the same renderer the
     * visitor saw. Some fields cannot redraw their stored value byte for byte (a
     * total posts "0" for a stored "0.00"), so a value counts as untouched when it
     * equals the stored one, or equals what the stored one sanitises to. Untouched
     * fields are never rewritten and never named in the audit note.
     *
     * @param mixed $old Stored value (null when the entry has no row for the field).
     * @param mixed $new Sanitised posted value.
     */
    public static function untouched( Field $field, $old, $new ): bool {
        $canon = static function ( $v ) use ( &$canon ) {
            if ( is_array( $v ) ) {
                $v = array_map( $canon, $v );
                return array_values( array_filter( $v, static fn( $x ) => "" !== $x && [] !== $x ) );
            }
            if ( null === $v || false === $v ) {
                return "";
            }
            return true === $v ? "1" : trim( (string) $v );
        };
        $n = $canon( $new );
        if ( $canon( $old ) === $n ) {
            return true;
        }
        return null !== $old && $canon( $field->sanitize( $old ) ) === $n;
    }

    /**
     * True for rows the plugin writes for itself (quiz score, created-post marker…),
     * which are not answers and must not be listed as if they were form fields.
     */
    public static function is_internal_field( string $field_id ): bool {
        return "" !== $field_id && "_" === $field_id[0];
    }

    public static function uneditable_types(): array {
        return (array) apply_filters(
            "trinity_forms_uneditable_field_types",
            // "total" is worked out by the server from the products; the editor
            // could only post back "0" over it (QA 10 Nov 2026).
            [ "payment", "signature", "file", "calculation", "html", "section", "page_break", "total" ]
        );
    }

    /**
     * The stored value of every field on an entry, decoded the way the field wrote it.
     *
     * @return array<string,mixed>
     */
    public static function values( int $entry_id ): array {
        global $wpdb;

        $meta = self::meta_table();
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT field_id, value FROM {$meta} WHERE entry_id = %d ORDER BY id ASC",
            absint( $entry_id )
        ), ARRAY_A );

        $out = [];
        foreach ( (array) $rows as $r ) {
            $raw = (string) $r["value"];
            // The pipeline JSON-encodes arrays and stores everything else as a
            // string, so decode symmetrically rather than guessing per type.
            $decoded = json_decode( $raw, true );
            $out[ $r["field_id"] ] = is_array( $decoded ) ? $decoded : $raw;
        }
        return $out;
    }

    /**
     * Write edited values back onto an entry.
     *
     * Mirrors Submission_Pipeline::store()'s meta handling — same JSON encoding,
     * same trinity_forms_entry_meta_pre_save filter — so an edited row is
     * indistinguishable from a submitted one. Fields absent from the form schema
     * are left untouched: they are usually meta from an older version of the form,
     * and silently dropping them would lose data on an unrelated edit.
     *
     * @param array<string,mixed> $sanitized field_id => already-sanitized value
     * @return int Number of fields written.
     */
    public static function update_values( int $entry_id, Form $form, array $sanitized ): int {
        global $wpdb;

        $meta_table = self::meta_table();
        $written    = 0;

        foreach ( $form->fields() as $field ) {
            if ( ! array_key_exists( $field->id, $sanitized ) ) {
                continue;
            }
            $value  = $sanitized[ $field->id ];
            $stored = is_array( $value ) ? wp_json_encode( $value ) : (string) $value;

            $row = apply_filters( "trinity_forms_entry_meta_pre_save", [
                "entry_id"    => $entry_id,
                "field_id"    => $field->id,
                "field_label" => $field->label,
                "field_type"  => $field->type,
                "value"       => $stored,
            ], $field, $sanitized );

            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            $exists = (int) $wpdb->get_var( $wpdb->prepare(
                "SELECT id FROM {$meta_table} WHERE entry_id = %d AND field_id = %s LIMIT 1",
                $entry_id,
                $field->id
            ) );

            if ( $exists ) {
                $wpdb->update( $meta_table, $row, [ "id" => $exists ], [ "%d", "%s", "%s", "%s", "%s" ], [ "%d" ] );
            } else {
                // A field added to the form after this entry was submitted has no
                // row yet; an edit is a legitimate way to fill it in.
                $wpdb->insert( $meta_table, $row, [ "%d", "%s", "%s", "%s", "%s" ] );
            }
            $written++;
        }

        do_action( "trinity_forms_entry_updated", $entry_id, $sanitized );
        return $written;
    }

    /**
     * Field types that can never be a useful list column.
     *
     * Layout and display-only fields hold no answer, and long-form or binary values
     * would blow the row height apart.
     *
     * @return array<int,string>
     */
    private static function non_column_types(): array {
        return [ "html", "section", "page_break", "signature", "file", "repeater" ];
    }

    /**
     * The fields of a form that may be shown as entry-list columns.
     *
     * @return array<string,string> field_id => label
     */
    public static function field_columns( int $form_id ): array {
        $form = Form_Manager::get( $form_id );
        if ( ! $form ) {
            return [];
        }

        $skip = self::non_column_types();
        $out  = [];
        foreach ( $form->fields() as $field ) {
            if ( in_array( $field->type, $skip, true ) ) {
                continue;
            }
            $out[ $field->id ] = $field->label ?: $field->id;
        }
        // Two fields may share a label (a Textarea and a Rich Text both "Message");
        // a column picker listing "Message" twice gives no way to choose between them.
        $counts = array_count_values( $out );
        foreach ( $out as $id => $label ) {
            if ( $counts[ $label ] > 1 && $label !== $id ) {
                $out[ $id ] = $label . " (" . $id . ")";
            }
        }
        return $out;
    }

    /**
     * The column selection for a form, per user.
     *
     * Stored per user rather than per site: which answers matter at a glance is a
     * job-shaped preference, and two people working the same form rarely want the
     * same three columns.
     *
     * @return array<int,string> field ids, empty meaning "none chosen"
     */
    public static function user_columns( int $form_id ): array {
        if ( $form_id < 1 ) {
            return [];
        }
        $stored = get_user_meta( get_current_user_id(), "trinity_forms_entry_columns_" . $form_id, true );
        if ( ! is_array( $stored ) ) {
            return [];
        }
        // A field removed from the form must not keep haunting the table.
        return array_values( array_intersect( $stored, array_keys( self::field_columns( $form_id ) ) ) );
    }

    /** @param array<int,string> $field_ids */
    public static function save_user_columns( int $form_id, array $field_ids ): void {
        if ( $form_id < 1 ) {
            return;
        }
        $valid = array_values( array_intersect( $field_ids, array_keys( self::field_columns( $form_id ) ) ) );
        update_user_meta( get_current_user_id(), "trinity_forms_entry_columns_" . $form_id, $valid );
    }

    /**
     * Values for a set of fields across a page of entries — one query, not one per cell.
     *
     * @param array<int,int>    $entry_ids
     * @param array<int,string> $field_ids
     * @return array<int,array<string,string>> entry_id => field_id => display value
     */
    public static function values_for( array $entry_ids, array $field_ids ): array {
        global $wpdb;

        $entry_ids = array_values( array_filter( array_map( "absint", $entry_ids ) ) );
        $field_ids = array_values( array_filter( $field_ids ) );
        if ( ! $entry_ids || ! $field_ids ) {
            return [];
        }

        $meta         = self::meta_table();
        $entry_holds  = implode( ",", array_fill( 0, count( $entry_ids ), "%d" ) );
        $field_holds  = implode( ",", array_fill( 0, count( $field_ids ), "%s" ) );

        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT entry_id, field_id, field_type, value FROM {$meta}
              WHERE entry_id IN ({$entry_holds}) AND field_id IN ({$field_holds})",
            ...array_merge( $entry_ids, $field_ids )
        ), ARRAY_A );

        // Read as people read them everywhere else (entry screen, mail, CSV): the
        // choice's label, not its stored key ("Opción A", not "a"); a fixed product
        // as its price; consent as Yes/No. Views printed the stored keys.
        $entries_table = self::table();
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
        $form_of = $wpdb->get_results( $wpdb->prepare(
            "SELECT id, form_id FROM {$entries_table} WHERE id IN ({$entry_holds})",
            ...$entry_ids
        ), ARRAY_A );
        $form_of = array_map( "intval", array_column( (array) $form_of, "form_id", "id" ) );
        $labels  = [];
        $amounts = [];

        $out = [];
        foreach ( (array) $rows as $r ) {
            $form_id = (int) ( $form_of[ (int) $r["entry_id"] ] ?? 0 );
            if ( ! isset( $labels[ $form_id ] ) ) {
                $labels[ $form_id ]  = Form_Manager::choice_labels( $form_id );
                $amounts[ $form_id ] = Form_Manager::display_configs( $form_id );
            }
            $out[ (int) $r["entry_id"] ][ $r["field_id"] ] = self::display_value(
                (string) $r["field_type"],
                (string) $r["value"],
                $labels[ $form_id ][ $r["field_id"] ] ?? [],
                false,
                $amounts[ $form_id ][ $r["field_id"] ] ?? []
            );
        }
        return $out;
    }

    /**
     * "Submitted by" for a page of rows — one query for the page, not one per row.
     *
     * @param array<int,int> $entry_ids
     * @return array<int,array{name?:string,email?:string,summary?:string}>
     */
    /** Whether a text field's id or label says it holds a person's name. */
    private static function looks_like_name( string $text ): bool {
        return (bool) preg_match( '/name|nombre|nome|\bnom\b|prénom|vorname|이름|성명|اسم|नाम|名前|姓名/iu', $text );
    }

    public static function senders( array $entry_ids ): array {
        global $wpdb;

        $entry_ids = array_values( array_filter( array_map( "absint", $entry_ids ) ) );
        if ( ! $entry_ids ) {
            return [];
        }

        $meta  = self::meta_table();
        $holds = implode( ",", array_fill( 0, count( $entry_ids ), "%d" ) );
        // Text and paragraph answers too: a form imported from Contact Form 7 has
        // its "Your name" as a plain text field, so the list showed only an email
        // with nothing to tell one message from the next.
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT entry_id, field_id, field_label, field_type, value FROM {$meta} WHERE entry_id IN ({$holds}) AND field_type IN ('email','name','text','textarea') ORDER BY id ASC",
            ...$entry_ids
        ) );

        $out      = [];
        $fallback = [];
        foreach ( (array) $rows as $m ) {
            $eid     = (int) $m->entry_id;
            $value   = (string) $m->value;
            $decoded = json_decode( $value, true );
            if ( is_array( $decoded ) ) {
                // The name field stores {first,last}.
                $value = trim( implode( " ", array_filter( [ $decoded["first"] ?? "", $decoded["last"] ?? "" ] ) ) );
            }
            $value = trim( $value );
            if ( "" === $value ) {
                continue;
            }
            if ( "email" === $m->field_type && empty( $out[ $eid ]["email"] ) ) {
                $out[ $eid ]["email"] = $value;
            } elseif ( "name" === $m->field_type && empty( $out[ $eid ]["name"] ) ) {
                $out[ $eid ]["name"] = $value;
            } elseif ( "text" === $m->field_type && empty( $fallback[ $eid ]["name"] ) && self::looks_like_name( (string) $m->field_id . " " . (string) $m->field_label ) ) {
                $fallback[ $eid ]["name"] = $value;
            } elseif ( in_array( $m->field_type, [ "text", "textarea" ], true ) && empty( $fallback[ $eid ]["summary"] ) ) {
                $fallback[ $eid ]["summary"] = wp_html_excerpt( preg_replace( '/\s+/u', " ", $value ), 80, "…" );
            }
        }
        foreach ( $fallback as $eid => $f ) {
            if ( empty( $out[ $eid ]["name"] ) && ! empty( $f["name"] ) ) {
                $out[ $eid ]["name"] = $f["name"];
            }
            if ( ! empty( $f["summary"] ) ) {
                $out[ $eid ]["summary"] = $f["summary"];
            }
        }
        return $out;
    }
}
