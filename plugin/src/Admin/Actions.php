<?php
/**
 * Every mutation the panel can trigger, with its security and its honest result
 * (G6.2).
 *
 * 0.3.0 had one `switch` with no `default` (an unknown operation did nothing and
 * said nothing), a purge that was not checked (a failed purge printed "Operación
 * completada.", S-SEC7) and a purge that ran even when the settings had not been
 * written. This class fixes all three:
 *
 * - capability first, from an injected string (`manage_network_options` on a
 *   network, S-SEC4);
 * - a dedicated nonce per operation (and per tab, for the settings form);
 * - a server-side confirmation field for every destructive operation, in
 *   addition to the `confirm()` the panel shows;
 * - unknown operations are an error notice, never a silent no-op;
 * - each operation returns `true|WP_Error`, the notice says exactly that, and
 *   the cache is purged **only** when a settings write actually happened and
 *   changed HTML that is stored and served.
 *
 * @package WeCache\Admin
 */

declare(strict_types=1);

namespace WeCache\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Actions {

	/** Hidden field that names the operation. */
	public const FIELD_OPERATION = 'we_cache_operation';

	/** Hidden field that names the settings tab being saved. */
	public const FIELD_TAB = 'we_cache_tab';

	/** Hidden field that a destructive operation has to carry back. */
	public const FIELD_CONFIRM = 'we_cache_confirm';

	/** Nonce field of every form. */
	public const FIELD_NONCE = 'we_cache_nonce';

	/** Field of the import form. */
	public const FIELD_JSON = 'we_cache_json';

	/** Prefix of every nonce action. */
	public const NONCE_PREFIX = 'we_cache_op_';

	public const OP_SAVE = 'save_settings';

	public const OP_IMPORT = 'import_settings';

	public const OP_RESET = 'reset_settings';

	public const OP_PURGE = 'purge_all';

	public const OP_INSTALL_DROPIN = 'install_dropin';

	public const OP_REMOVE_DROPIN = 'remove_dropin';

	public const OP_REPLACE_DROPIN = 'replace_dropin';

	public const OP_ENABLE = 'enable_engine';

	public const OP_DISABLE = 'disable_engine';

	public const OP_DEBUG_ON = 'debug_on';

	public const OP_DEBUG_OFF = 'debug_off';

	/** Operations implemented here, in addition to the registered ones. */
	public const BUILT_IN = array(
		self::OP_SAVE,
		self::OP_IMPORT,
		self::OP_RESET,
		self::OP_PURGE,
	);

	/** Operations that need the confirmation field. */
	public const DESTRUCTIVE = array(
		self::OP_IMPORT,
		self::OP_RESET,
		self::OP_PURGE,
		self::OP_REMOVE_DROPIN,
		self::OP_REPLACE_DROPIN,
	);

	private Settings $settings;

	private Notices $notices;

	/**
	 * Purge callback: returns how many pages were removed, or why it could not.
	 *
	 * @var callable(): (int|\WP_Error)
	 */
	private $purge;

	/** Capability the whole screen and every action require. */
	private string $capability;

	/**
	 * Operations the integration adds (drop-in, engine, proxy…).
	 *
	 * @var array<string, array{label: string, callback: callable(): (true|\WP_Error), destructive: bool}>
	 */
	private array $operations;

	/**
	 * @param Settings                                                                                        $settings   Settings service.
	 * @param Notices                                                                                         $notices    Per-user notices.
	 * @param callable(): (int|\WP_Error)                                                                     $purge      Purge callback.
	 * @param string                                                                                          $capability Capability every action requires.
	 * @param array<string, array{label?: string, callback: callable(): (true|\WP_Error), destructive?: bool}> $operations Extra operations.
	 */
	public function __construct( Settings $settings, Notices $notices, callable $purge, string $capability, array $operations = array() ) {
		$this->settings   = $settings;
		$this->notices    = $notices;
		$this->purge      = $purge;
		$this->capability = $capability;
		$this->operations = array();

		foreach ( $operations as $name => $operation ) {
			$this->operations[ (string) $name ] = array(
				'label'       => isset( $operation['label'] ) ? (string) $operation['label'] : (string) $name,
				'callback'    => $operation['callback'],
				'destructive' => (bool) ( $operation['destructive'] ?? false ),
			);
		}
	}

	/**
	 * Capability every action of this screen requires.
	 */
	public function capability(): string {
		return $this->capability;
	}

	/**
	 * Notices shared with the renderer.
	 */
	public function notices(): Notices {
		return $this->notices;
	}

	/**
	 * Settings service the actions write through.
	 */
	public function settings(): Settings {
		return $this->settings;
	}

	/**
	 * Nonce action of one operation. The settings form gets one per tab, so a
	 * nonce issued for Cache cannot be replayed to save Archivos.
	 */
	public static function nonce_action( string $operation, string $tab = '' ): string {
		return self::NONCE_PREFIX . $operation . ( '' === $tab ? '' : '_' . $tab );
	}

	/**
	 * Whether an operation exists: built here or registered by the integration.
	 */
	public function is_known( string $operation ): bool {
		return in_array( $operation, self::BUILT_IN, true ) || array_key_exists( $operation, $this->operations );
	}

	/**
	 * Whether the operation needs the confirmation field.
	 */
	public function is_destructive( string $operation ): bool {
		if ( in_array( $operation, self::DESTRUCTIVE, true ) ) {
			return true;
		}

		return isset( $this->operations[ $operation ] ) && $this->operations[ $operation ]['destructive'];
	}

	/**
	 * Label of a registered operation, for the panel and for messages.
	 */
	public function label( string $operation ): string {
		return $this->operations[ $operation ]['label'] ?? $operation;
	}

	/**
	 * Run one operation from a submitted request.
	 *
	 * The request arrives unslashed from the integration; this method never reads
	 * a superglobal itself, so it is testable without WordPress request state.
	 *
	 * @param array<string, mixed> $request Submitted values (POST or GET).
	 * @return true|\WP_Error
	 */
	public function handle( array $request ) {
		if ( ! current_user_can( $this->capability ) ) {
			return $this->fail( new \WP_Error( 'we_cache_forbidden', __( 'Sin permisos.', 'we-cache' ) ) );
		}

		$operation = $this->operation( $request );

		if ( ! $this->is_known( $operation ) ) {
			return $this->fail(
				new \WP_Error(
					'we_cache_unknown_operation',
					sprintf(
						/* translators: %s: name of the operation that was requested. */
						__( 'Operación desconocida: %s.', 'we-cache' ),
						'' === $operation ? __( '(vacía)', 'we-cache' ) : $operation
					)
				)
			);
		}

		$nonce = $this->nonce( $request );

		if ( ! wp_verify_nonce( $nonce, $this->expected_nonce_action( $operation, $request ) ) ) {
			return $this->fail( new \WP_Error( 'we_cache_bad_nonce', __( 'La sesión expiró o el formulario no es de este panel. Recargá la página y volvé a intentarlo.', 'we-cache' ) ) );
		}

		if ( $this->is_destructive( $operation ) && $operation !== $this->confirmation( $request ) ) {
			return $this->fail( new \WP_Error( 'we_cache_confirm_required', __( 'La acción es destructiva y necesita confirmación: volvé a intentarlo desde el panel.', 'we-cache' ) ) );
		}

		return $this->run( $operation, $request );
	}

	/**
	 * The nonce this operation expects, including the tab for the settings form.
	 *
	 * @param string               $operation Operation name.
	 * @param array<string, mixed> $request   Submitted values.
	 */
	public function expected_nonce_action( string $operation, array $request ): string {
		$tab = self::OP_SAVE === $operation ? $this->tab( $request ) : '';

		return self::nonce_action( $operation, $tab );
	}

	/**
	 * Save the submitted values of a tab (without the HTTP plumbing).
	 *
	 * Used by the WP-CLI bridge and by tests; `handle()` is what the panel calls.
	 *
	 * @param string               $tab     Tab id.
	 * @param array<string, mixed> $request Submitted values.
	 * @return true|\WP_Error
	 */
	public function save_tab( string $tab, array $request ) {
		$result = $this->settings->save_tab( $tab, $request );

		if ( is_wp_error( $result ) ) {
			return $this->fail( $result );
		}

		return $this->settle( __( 'Ajustes guardados.', 'we-cache' ) );
	}

	/**
	 * @param string               $operation Operation name.
	 * @param array<string, mixed> $request   Submitted values.
	 * @return true|\WP_Error
	 */
	private function run( string $operation, array $request ) {
		switch ( $operation ) {
			case self::OP_SAVE:
				return $this->save_tab( $this->tab( $request ), $request );

			case self::OP_IMPORT:
				$json = $request[ self::FIELD_JSON ] ?? '';
				$json = is_string( $json ) ? $json : '';

				if ( '' === trim( $json ) ) {
					return $this->fail( new \WP_Error( 'we_cache_import_empty', __( 'Pegá el contenido del archivo de ajustes antes de importar.', 'we-cache' ) ) );
				}

				$imported = $this->settings->import( $json );

				if ( is_wp_error( $imported ) ) {
					return $this->fail( $imported );
				}

				return $this->settle( __( 'Ajustes importados.', 'we-cache' ) );

			case self::OP_RESET:
				$reset = $this->settings->reset();

				if ( is_wp_error( $reset ) ) {
					return $this->fail( $reset );
				}

				return $this->settle( __( 'Ajustes restablecidos a los valores por defecto.', 'we-cache' ) );

			case self::OP_PURGE:
				return $this->purge_all();
		}

		$callback = $this->operations[ $operation ]['callback'] ?? null;

		if ( null === $callback ) {
			// Unreachable through handle(): is_known() already answered.
			return $this->fail( new \WP_Error( 'we_cache_unknown_operation', __( 'Operación desconocida.', 'we-cache' ) ) );
		}

		$result = call_user_func( $callback );

		if ( is_wp_error( $result ) ) {
			return $this->fail( $result );
		}

		return $this->complete(
			sprintf(
				/* translators: %s: label of the operation that just finished. */
				__( 'Listo: %s.', 'we-cache' ),
				$this->label( $operation )
			)
		);
	}

	/**
	 * Purge everything and report what happened.
	 *
	 * @return true|\WP_Error
	 */
	private function purge_all() {
		$result = call_user_func( $this->purge );

		if ( is_wp_error( $result ) ) {
			return $this->fail(
				new \WP_Error(
					'we_cache_purge_failed',
					sprintf(
						/* translators: %s: reason the purge failed. */
						__( 'No se pudo invalidar la cache: %s', 'we-cache' ),
						$result->get_error_message()
					)
				)
			);
		}

		$count = (int) $result;

		if ( 0 === $count ) {
			return $this->complete( __( 'La cache ya estaba vacía: no había páginas para borrar.', 'we-cache' ) );
		}

		return $this->complete(
			sprintf(
				/* translators: %s: number of removed cached pages. */
				_n( 'Cache invalidada: %s página borrada.', 'Cache invalidada: %s páginas borradas.', $count, 'we-cache' ),
				(string) $count
			)
		);
	}

	/**
	 * Finish a settings write: purge only when HTML actually changed.
	 *
	 * @param string $message Honest message of the write itself.
	 * @return true|\WP_Error
	 */
	private function settle( string $message ) {
		if ( ! $this->settings->last_save_affected_html() ) {
			return $this->complete( $message );
		}

		$result = call_user_func( $this->purge );

		if ( is_wp_error( $result ) ) {
			return $this->fail(
				new \WP_Error(
					'we_cache_purge_failed',
					sprintf(
						/* translators: 1: result of the settings write, 2: reason the purge failed. */
						__( '%1$s Los ajustes se guardaron, pero no se pudo invalidar la cache: %2$s', 'we-cache' ),
						$message,
						$result->get_error_message()
					)
				)
			);
		}

		return $this->complete(
			sprintf(
				/* translators: %s: result of the settings write. */
				__( '%s Se invalidó la cache porque el cambio afecta al HTML.', 'we-cache' ),
				$message
			)
		);
	}

	/**
	 * Store a success notice.
	 *
	 * @param string $message Message.
	 * @return true
	 */
	private function complete( string $message ): bool {
		$this->notices->push( Notices::SUCCESS, $message );

		return true;
	}

	/**
	 * Store an error notice and hand the error back to the caller.
	 */
	private function fail( \WP_Error $error ): \WP_Error {
		$message = $error->get_error_message();

		$this->notices->push( Notices::ERROR, '' === $message ? __( 'La operación falló.', 'we-cache' ) : $message );

		return $error;
	}

	/**
	 * @param array<string, mixed> $request Submitted values.
	 */
	private function operation( array $request ): string {
		$operation = $request[ self::FIELD_OPERATION ] ?? '';

		return is_string( $operation ) ? sanitize_key( $operation ) : '';
	}

	/**
	 * @param array<string, mixed> $request Submitted values.
	 */
	private function tab( array $request ): string {
		$tab = $request[ self::FIELD_TAB ] ?? '';

		return is_string( $tab ) ? sanitize_key( $tab ) : '';
	}

	/**
	 * @param array<string, mixed> $request Submitted values.
	 */
	private function confirmation( array $request ): string {
		$confirmation = $request[ self::FIELD_CONFIRM ] ?? '';

		return is_string( $confirmation ) ? sanitize_key( $confirmation ) : '';
	}

	/**
	 * The nonce of the request, from our own field or from a nonce URL.
	 *
	 * @param array<string, mixed> $request Submitted values.
	 */
	private function nonce( array $request ): string {
		$nonce = $request[ self::FIELD_NONCE ] ?? $request['_wpnonce'] ?? '';

		return is_string( $nonce ) ? $nonce : '';
	}
}
