<?php
/**
 * Loading, sanitising, saving, exporting and importing the panel's values (G6.1).
 *
 * Three promises this class keeps:
 *
 * 1. **Nothing is stored unsanitised.** `values()` sanitises whatever is on disk
 *    through `Schema`, and so does `save_tab()` with the submitted form, so a
 *    hand-edited `config.php` or a hand-written JSON cannot put a value in the
 *    drop-in's path that the panel would never produce.
 * 2. **A failed write is a `WP_Error`, never a `true`.** The caller can only
 *    report the truth, and it only purges when the write happened.
 * 3. **`last_save_affected_html()` says whether the change touched the stored
 *    HTML.** TTL or a header does not; the mobile variant, the ignored query
 *    parameters or any CSS/JS optimizer does, and only then is the cache purged.
 *
 * Import is deliberately strict: a size ceiling, valid JSON, a known schema
 * version and **no unknown keys**. A key nobody reads is a setting the operator
 * believes they changed.
 *
 * @package WeCache\Admin
 */

declare(strict_types=1);

namespace WeCache\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Settings {

	/** Format version of the export file. */
	public const EXPORT_VERSION = 1;

	/** Marker written into the export file. */
	public const EXPORT_PLUGIN = 'we-cache';

	/** Ceiling of an imported file: 64 KB is more than the whole schema. */
	public const MAX_IMPORT_BYTES = 65536;

	/** How many unknown keys are named before the message says "and more". */
	private const MAX_NAMED_KEYS = 10;

	/** Where the values live. */
	private Storage $storage;

	/** Whether the last successful save changed HTML that is stored and served. */
	private bool $last_save_affected_html = false;

	/**
	 * @param Storage $storage Where the groups are read and written.
	 */
	public function __construct( Storage $storage ) {
		$this->storage = $storage;
	}

	/**
	 * Storage this service writes through.
	 */
	public function storage(): Storage {
		return $this->storage;
	}

	/**
	 * Sanitised values of one group, read from storage.
	 *
	 * @param string $group Group name.
	 * @return array<string, mixed>
	 */
	public function values( string $group ): array {
		return Schema::sanitize( $group, $this->storage->load( $group ) );
	}

	/**
	 * Sanitised values of every group.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public function all(): array {
		$values = array();

		foreach ( Schema::groups() as $group ) {
			$values[ $group ] = $this->values( $group );
		}

		return $values;
	}

	/**
	 * Value of one field, ready to paint.
	 *
	 * @param Field $field Field definition.
	 * @return mixed
	 */
	public function value( Field $field ) {
		return Schema::get_path( $this->values( $field->group() ), $field->path() );
	}

	/**
	 * Save the controls of one tab.
	 *
	 * Only the fields of that tab are read from the request; every other key of
	 * the group keeps its stored value. A tab with no fields (Panel,
	 * Diagnóstico, Herramientas) is a no-op that succeeds.
	 *
	 * @param string               $tab     Tab id, one of `Schema::tabs()`.
	 * @param array<string, mixed> $request Submitted values, unslashed.
	 * @return true|\WP_Error
	 */
	public function save_tab( string $tab, array $request ) {
		$this->last_save_affected_html = false;

		if ( ! array_key_exists( $tab, Schema::tabs() ) ) {
			return new \WP_Error( 'we_cache_unknown_tab', __( 'La pestaña no existe.', 'we-cache' ) );
		}

		$groups = Schema::groups_for_tab( $tab );

		if ( array() === $groups ) {
			return true;
		}

		$pending  = array();
		$affected = false;

		foreach ( $groups as $group ) {
			$before = $this->values( $group );
			$after  = Schema::sanitize( $group, $this->merge_form( $before, $tab, $request ) );

			if ( $after === $before ) {
				continue;
			}

			$pending[ $group ] = $after;

			if ( Schema::affects_html_change( $group, $before, $after ) ) {
				$affected = true;
			}
		}

		foreach ( $pending as $group => $values ) {
			$written = $this->write( $group, $values );

			if ( is_wp_error( $written ) ) {
				return $written;
			}
		}

		$this->last_save_affected_html = $affected;

		return true;
	}

	/**
	 * Save whole groups, used by import and reset.
	 *
	 * Groups absent from `$groups` are left untouched.
	 *
	 * @param array<string, array<string, mixed>> $groups Group values.
	 * @return true|\WP_Error
	 */
	public function save_all( array $groups ) {
		$this->last_save_affected_html = false;

		$pending  = array();
		$affected = false;

		foreach ( Schema::groups() as $group ) {
			if ( ! array_key_exists( $group, $groups ) || ! is_array( $groups[ $group ] ) ) {
				continue;
			}

			$before = $this->values( $group );
			$after  = Schema::sanitize( $group, $groups[ $group ] );

			if ( $after === $before ) {
				continue;
			}

			$pending[ $group ] = $after;

			if ( Schema::affects_html_change( $group, $before, $after ) ) {
				$affected = true;
			}
		}

		foreach ( $pending as $group => $values ) {
			$written = $this->write( $group, $values );

			if ( is_wp_error( $written ) ) {
				return $written;
			}
		}

		$this->last_save_affected_html = $affected;

		return true;
	}

	/**
	 * Put every group back to its safe default.
	 *
	 * @return true|\WP_Error
	 */
	public function reset() {
		return $this->save_all( Schema::defaults() );
	}

	/**
	 * Whether the last save changed the HTML that is stored and served.
	 *
	 * The caller purges only when this is true (G6.1).
	 */
	public function last_save_affected_html(): bool {
		return $this->last_save_affected_html;
	}

	/**
	 * The whole configuration as a JSON file.
	 */
	public function export(): string {
		$payload = array(
			'version' => self::EXPORT_VERSION,
			'plugin'  => self::EXPORT_PLUGIN,
			'groups'  => $this->all(),
		);

		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Pure module: wp_json_encode() only exists with WordPress loaded and the export is exercised without it.
		$json = json_encode( $payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );

		return false === $json ? '{}' : $json;
	}

	/**
	 * Load a JSON export.
	 *
	 * Rejects: a file over the ceiling, invalid JSON, a payload that is not our
	 * shape, an unknown schema version, an unknown group and any unknown key.
	 *
	 * @param string $json Raw file contents.
	 * @return true|\WP_Error
	 */
	public function import( string $json ) {
		if ( strlen( $json ) > self::MAX_IMPORT_BYTES ) {
			return new \WP_Error(
				'we_cache_import_too_large',
				sprintf(
					/* translators: %d: maximum size of the import file in kilobytes. */
					__( 'El archivo es demasiado grande: el máximo son %d KB.', 'we-cache' ),
					(int) ( self::MAX_IMPORT_BYTES / 1024 )
				)
			);
		}

		$decoded = json_decode( $json, true );

		if ( JSON_ERROR_NONE !== json_last_error() ) {
			return new \WP_Error( 'we_cache_import_invalid_json', __( 'El archivo no es JSON válido.', 'we-cache' ) );
		}

		if ( ! is_array( $decoded ) || array() === $decoded ) {
			return new \WP_Error( 'we_cache_import_invalid_shape', __( 'El archivo no tiene la forma de un export de We Cache.', 'we-cache' ) );
		}

		$unknown_top = array_diff( array_keys( $decoded ), array( 'version', 'plugin', 'groups' ) );

		if ( array() !== $unknown_top ) {
			return $this->unknown_keys_error( $unknown_top );
		}

		if ( self::EXPORT_PLUGIN !== ( $decoded['plugin'] ?? '' ) ) {
			return new \WP_Error( 'we_cache_import_foreign', __( 'El archivo no lo generó We Cache.', 'we-cache' ) );
		}

		if ( self::EXPORT_VERSION !== (int) ( $decoded['version'] ?? 0 ) ) {
			return new \WP_Error( 'we_cache_import_version', __( 'El archivo es de otra versión del plugin y no se puede importar.', 'we-cache' ) );
		}

		$groups = $decoded['groups'] ?? null;

		if ( ! is_array( $groups ) || array() === $groups ) {
			return new \WP_Error( 'we_cache_import_invalid_shape', __( 'El archivo no trae ningún grupo de ajustes.', 'we-cache' ) );
		}

		$unknown_groups = array_diff( array_keys( $groups ), Schema::groups() );

		if ( array() !== $unknown_groups ) {
			return $this->unknown_keys_error( $unknown_groups );
		}

		$merged = array();

		foreach ( $groups as $group => $values ) {
			$group = (string) $group;

			if ( ! is_array( $values ) ) {
				return new \WP_Error( 'we_cache_import_invalid_shape', __( 'Un grupo del archivo no es una lista de ajustes.', 'we-cache' ) );
			}

			$unknown = Schema::unknown_keys( $group, $values );

			if ( array() !== $unknown ) {
				return $this->unknown_keys_error( $unknown );
			}

			$merged[ $group ] = self::merge_values( $this->values( $group ), $values );
		}

		return $this->save_all( $merged );
	}

	/**
	 * Error listing the keys an import file brought that the schema does not know.
	 *
	 * @param array<int, string> $keys Offending keys.
	 */
	private function unknown_keys_error( array $keys ): \WP_Error {
		$keys = array_values( array_map( 'strval', $keys ) );
		$cut  = array_slice( $keys, 0, self::MAX_NAMED_KEYS );
		$list = implode( ', ', $cut );

		if ( count( $keys ) > self::MAX_NAMED_KEYS ) {
			$list .= ', …';
		}

		return new \WP_Error(
			'we_cache_import_unknown_key',
			sprintf(
				/* translators: %s: comma separated list of setting keys. */
				__( 'El archivo trae claves que este plugin no conoce: %s.', 'we-cache' ),
				$list
			)
		);
	}

	/**
	 * Read the controls of one tab out of a submitted form.
	 *
	 * A missing checkbox is "unchecked", not "unchanged": that is how HTML forms
	 * work. Every other control that is absent keeps its stored value.
	 *
	 * @param array<string, mixed> $current Stored values of the group.
	 * @param string               $tab     Tab id.
	 * @param array<string, mixed> $request Submitted values.
	 * @return array<string, mixed>
	 */
	private function merge_form( array $current, string $tab, array $request ): array {
		$merged = $current;

		foreach ( Schema::fields_for_tab( $tab ) as $field ) {
			if ( $field->hidden() ) {
				continue;
			}

			$name = $field->input_name();

			if ( Field::TYPE_BOOL === $field->type() ) {
				$merged = Schema::set_path( $merged, $field->path(), ! empty( $request[ $name ] ) );

				continue;
			}

			if ( ! array_key_exists( $name, $request ) ) {
				continue;
			}

			$value = $request[ $name ];

			// The list controls are textareas of one item per line: the array-only
			// list types expect the array the form does not send.
			if ( is_string( $value ) && in_array( $field->type(), array( Field::TYPE_STRINGS, Field::TYPE_TOKENS ), true ) ) {
				$value = self::split_lines( $value );
			}

			$merged = Schema::set_path( $merged, $field->path(), $value );
		}

		return $merged;
	}

	/**
	 * Split a textarea into a list of values.
	 *
	 * @param string $text Submitted text.
	 * @return list<string>
	 */
	private static function split_lines( string $text ): array {
		$parts = preg_split( '/[\r\n,]+/', $text );
		$items = array();

		foreach ( false === $parts ? array() : $parts as $part ) {
			$part = trim( (string) $part );

			if ( '' !== $part ) {
				$items[] = $part;
			}
		}

		return $items;
	}

	/**
	 * Persist one group, turning a storage bug into an honest error.
	 *
	 * @param string               $group  Group name.
	 * @param array<string, mixed> $values Sanitised values.
	 * @return true|\WP_Error
	 */
	private function write( string $group, array $values ) {
		$result = $this->storage->save( $group, $values );

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		if ( true !== $result ) {
			return new \WP_Error(
				'we_cache_settings_write_failed',
				sprintf(
					/* translators: %s: name of the settings group. */
					__( 'No se pudieron guardar los ajustes de %s en el almacenamiento del plugin.', 'we-cache' ),
					Schema::group_label( $group )
				)
			);
		}

		return true;
	}

	/**
	 * Recursively overlay the imported values on the stored ones, so a partial
	 * file keeps everything it does not mention.
	 *
	 * @param array<string, mixed> $base     Stored values.
	 * @param array<string, mixed> $override Imported values.
	 * @return array<string, mixed>
	 */
	private static function merge_values( array $base, array $override ): array {
		foreach ( $override as $key => $value ) {
			if ( is_array( $value ) && isset( $base[ $key ] ) && is_array( $base[ $key ] ) && ! self::is_list( $value ) ) {
				$base[ $key ] = self::merge_values( $base[ $key ], $value );

				continue;
			}

			$base[ $key ] = $value;
		}

		return $base;
	}

	/**
	 * @param array<mixed> $values Values.
	 */
	private static function is_list( array $values ): bool {
		return array_values( $values ) === $values;
	}
}
