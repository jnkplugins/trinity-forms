/**
 * The quiz "Correct answer" picker, shared by the block editor (Radio, Dropdown)
 * and the Visual Builder.
 *
 * Up to 2.29.0 this was a free-text box asking for the option *value*. People
 * typed the label ("Dilwale Dulhania Le Jayenge") while the stored value is a
 * slug ("dilwale_dulhania_le_jayenge"), so the answer never matched, and a typo
 * made a question impossible to get right. Now you pick one of the choices.
 *
 * An old answer is still found when it names a choice by its label; one that
 * names no choice is kept and flagged so it can be fixed, never silently lost.
 */
import { SelectControl } from "@wordpress/components";
import { __, sprintf } from "@wordpress/i18n";

const norm = ( s ) => String( s ?? "" ).trim().toLowerCase();

export function CorrectAnswerControl( { options, value, onChange } ) {
	const opts  = Array.isArray( options ) ? options : [];
	const match = opts.find( ( o ) => norm( o.value ) === norm( value ) )
		|| opts.find( ( o ) => norm( o.label ) === norm( value ) );
	const current = match ? String( match.value ) : String( value || "" );
	const list = [ { label: __( "None (not a quiz question)", "trinity-forms" ), value: "" } ].concat(
		opts.map( ( o ) => ( { label: String( o.label || o.value ), value: String( o.value ) } ) )
	);
	const orphan = value && ! match;
	if ( orphan ) {
		/* translators: %s: the stored correct answer. */
		list.push( { label: sprintf( __( "%s (not one of the choices)", "trinity-forms" ), value ), value: String( value ) } );
	}
	return (
		<SelectControl
			__next40pxDefaultSize
			__nextHasNoMarginBottom
			label={ __( "Correct answer (quiz)", "trinity-forms" ) }
			help={ orphan
				? __( "This answer is not one of the choices, so nobody can get it right. Pick the right choice.", "trinity-forms" )
				: __( "Pick the choice that scores points. Leave it on None for a normal form.", "trinity-forms" ) }
			value={ current }
			options={ list }
			onChange={ onChange }
		/>
	);
}
