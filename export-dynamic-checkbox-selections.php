<?php
/**
 * Gravity Perks // Populate Anything // Export Checkbox Selections Reliably
 * https://gravitywiz.com/documentation/gravity-forms-populate-anything/
 *
 * Fixes two export gaps for checkbox fields on one form:
 *
 * 1. Populate Anything checkbox fields. The native export only offers the placeholder
 *    inputs from the form editor ("First Choice", "Second Choice", ...), and selections
 *    saved to other inputs export blank. Each such field gets a single
 *    "{Field Label} (Selections)" column listing every saved selection, using the label
 *    recorded when the entry was submitted.
 *
 * 2. Regular checkbox fields whose saved inputs do not line up with their choices (e.g. a
 *    "Dorothy Day House" selection saved in the first input). Each choice column shows
 *    the choice when it was selected, wherever it was saved.
 *
 * Usage: on Forms > Import/Export > Export Entries, select the "(Selections)" columns and
 * any regular checkbox columns you need.
 */
class GPPA_Export_Dynamic_Checkboxes {

	private $form_id;
	private $separator;
	private $meta_cache = array();

	public function __construct( $form_id, $separator = '; ' ) {
		$this->form_id   = (int) $form_id;
		$this->separator = $separator;
		add_filter( 'gform_export_fields', array( $this, 'export_fields' ) );
		add_filter( 'gform_export_field_value', array( $this, 'export_value' ), 10, 4 );
	}

	/**
	 * Collapse each Populate Anything checkbox field placeholder inputs into one column.
	 * The first input is kept as-is (including its key) and only relabeled, so Gravity Forms
	 * still lists it on the export screen.
	 */
	public function export_fields( $form ) {

		if ( (int) rgar( $form, 'id' ) !== $this->form_id ) {
			return $form;
		}

		foreach ( $form['fields'] as $field ) {
			if ( $this->is_dynamic_checkbox( $field ) && ! empty( $field->inputs ) ) {
				$first          = reset( $field->inputs );
				$first['label'] = sprintf( '%s (Selections)', wp_strip_all_tags( $field->label ) );
				$field->inputs  = array( $first );
			}
		}

		return $form;
	}

	public function export_value( $value, $form_id, $field_id, $entry ) {

		if ( (int) $form_id !== $this->form_id ) {
			return $value;
		}

		$field = GFAPI::get_field( $form_id, absint( $field_id ) );
		if ( ! $field || $field->get_input_type() !== 'checkbox' ) {
			return $value;
		}

		$selections = $this->get_selections( $field->id, $entry['id'] );
		$is_column  = strpos( (string) $field_id, '.' ) !== false;

		// Populate Anything field: its one column (or a whole-field column) lists every selection.
		if ( $this->is_dynamic_checkbox( $field ) ) {
			if ( $is_column && (string) $field_id !== $this->column_id( $field ) ) {
				return $value;
			}
			if ( ! is_callable( 'gp_populate_anything' ) ) {
				return implode( $this->separator, array_map( array( $this, 'to_text' ), $selections ) );
			}
			$labels = array();
			foreach ( $selections as $selected ) {
				$label    = gp_populate_anything()->get_submitted_choice_label( $selected, $field, $entry['id'] );
				$labels[] = $this->to_text( rgblank( $label ) ? $selected : $label );
			}
			return implode( $this->separator, $labels );
		}

		// Regular checkbox field, whole-field column: every selection.
		if ( ! $is_column ) {
			return implode( $this->separator, array_map( array( $this, 'to_text' ), $selections ) );
		}

		// Regular checkbox field, one choice column: that choice, if it was selected anywhere.
		$choice_value = $this->get_choice_value_for_input( $field, $field_id );
		if ( $choice_value === null ) {
			return $value;
		}
		$normalized = array_map( array( $this, 'to_text' ), $selections );

		return in_array( $this->to_text( $choice_value ), $normalized, true ) ? $this->to_text( $choice_value ) : '';
	}

	private function is_dynamic_checkbox( $field ) {
		return $field && $field->{'gppa-choices-enabled'} && $field->get_input_type() === 'checkbox';
	}

	private function column_id( $field ) {
		$first = is_array( $field->inputs ) ? reset( $field->inputs ) : null;
		return $first ? (string) $first['id'] : $field->id . '.1';
	}

	// Inputs and choices share an order, so the Nth input belongs to the Nth choice.
	private function get_choice_value_for_input( $field, $input_id ) {
		foreach ( array_values( (array) $field->inputs ) as $index => $input ) {
			if ( (string) $input['id'] === (string) $input_id ) {
				$choice = rgar( array_values( (array) $field->choices ), $index );
				return $choice ? rgar( $choice, 'value' ) : null;
			}
		}
		return null;
	}

	/**
	 * Every non-empty saved input for the field ("30.1", "30.4", "30.17", ...), in input order.
	 * Read straight from entry meta so inputs missing from the form definition are included.
	 */
	private function get_selections( $field_id, $entry_id ) {

		$selections = array();
		foreach ( $this->get_entry_meta( $entry_id ) as $key => $meta_value ) {
			if ( preg_match( '/^' . preg_quote( (string) $field_id, '/' ) . '\.(\d+)$/', $key, $match ) && ! rgblank( $meta_value ) ) {
				$selections[ (int) $match[1] ] = $meta_value;
			}
		}

		ksort( $selections, SORT_NUMERIC );

		return array_values( $selections );
	}

	// One query per entry, shared by all of the forms checkbox fields.
	private function get_entry_meta( $entry_id ) {
		global $wpdb;

		if ( ! isset( $this->meta_cache[ $entry_id ] ) ) {
			$table = GFFormsModel::get_entry_meta_table_name();
			$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT meta_key, meta_value FROM {$table} WHERE entry_id = %d", $entry_id ) );

			// Keep the cache from growing across a large export.
			$this->meta_cache = array( $entry_id => wp_list_pluck( $rows, 'meta_value', 'meta_key' ) );
		}

		return $this->meta_cache[ $entry_id ];
	}

	// Labels can contain <br> and entities from the post data; flatten to plain text.
	public function to_text( $label ) {
		$label = preg_replace( '/<br\s*\/?>/i', ' ', (string) $label );
		$label = html_entity_decode( wp_strip_all_tags( $label ), ENT_QUOTES, 'UTF-8' );

		return trim( preg_replace( '/\s+/', ' ', $label ) );
	}

}

// Configuration: form ID, and optionally the separator between multiple selections in one cell.
new GPPA_Export_Dynamic_Checkboxes( 86 );
