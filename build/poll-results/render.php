<?php
defined( "ABSPATH" ) || exit;

// The same output as the shortcode, so the two can never disagree.
$tf_poll_results = \TrinityForms\Poll_Results::shortcode( [
    "id"         => (int) ( $attributes["formId"] ?? 0 ),
    "field"      => (string) ( $attributes["field"] ?? "" ),
    "after_vote" => ! empty( $attributes["afterVote"] ) ? "1" : "0",
] );
echo $tf_poll_results; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped inside Poll_Results::shortcode().
