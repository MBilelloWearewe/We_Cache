<?php
/**
 * The settings screen: nine tabs, one schema, every output escaped (G6.1–G6.3).
 *
 * The screen is a pure renderer over three collaborators: the `Schema` says what
 * every control is, `Settings` says what its value is, `Actions` owns the
 * mutations. It never reads a superglobal, never calls `get_option()` and never
 * decides a capability: the capability string is injected, so a network passes
 * `manage_network_options` and a site `manage_options` (S-SEC4).
 *
 * Two rules the markup keeps:
 *
 * - Every form carries its own nonce, built from `Actions::nonce_action()`, and
 *   every destructive form also carries the confirmation field plus the
 *   `confirm()` the browser shows (G6.2).
 * - Every value that comes from the database, from a probe or from the request is
 *   escaped on output with the escaping function that matches where it lands.
 *
 * The runtime data the panel shows (engine counters, diagnostics, log) arrives
 * as `$context`: the integration builds it once per render and owns the calls to
 * `Engine::stats()`, `Stats::summary()`, `Diagnostics::collect()` and the log
 * tail. That is what keeps "one `Engine::stats()` per render" true no matter how
 * many rows the table paints.
 *
 * @package WeCache\Admin
 */

declare(strict_types=1);

namespace WeCache\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Page {

	/** Screen slug. */
	public const SLUG = 'we-cache';

	/** Query argument that selects a tab. */
	public const TAB_ARG = 'tab';

	/** How many diagnostics rows are painted before the list is cut. */
	public const MAX_DIAGNOSTIC_ROWS = 100;

	/** How many log lines are painted before the list is cut. */
	public const MAX_LOG_LINES = 200;

	private Settings $settings;

	private Notices $notices;

	/** Capability that governs the screen and every action. */
	private string $capability;

	/** Screen URL, already built by the integration (site or network admin). */
	private string $page_url;

	/** `admin-post.php` URL. */
	private string $form_url;

	/** `admin_post_<action>` hook suffix. */
	private string $form_action;

	/**
	 * @param Settings $settings    Settings service.
	 * @param Notices  $notices     Per-user notices.
	 * @param string   $capability  Capability the screen requires.
	 * @param string   $page_url    Screen URL, built by the integration.
	 * @param string   $form_url    `admin-post.php` URL.
	 * @param string   $form_action `admin_post_<action>` hook suffix.
	 */
	public function __construct(
		Settings $settings,
		Notices $notices,
		string $capability,
		string $page_url,
		string $form_url,
		string $form_action = 'we_cache_admin'
	) {
		$this->settings    = $settings;
		$this->notices     = $notices;
		$this->capability  = $capability;
		$this->page_url    = $page_url;
		$this->form_url    = $form_url;
		$this->form_action = $form_action;
	}

	/**
	 * Capability the screen requires.
	 */
	public function capability(): string {
		return $this->capability;
	}

	/**
	 * `admin_post_<action>` hook suffix every form posts to.
	 */
	public function form_action(): string {
		return $this->form_action;
	}

	/**
	 * Notices shared with the action handler.
	 */
	public function notices(): Notices {
		return $this->notices;
	}

	/**
	 * Whether the current user may see and use the screen.
	 */
	public function can_manage(): bool {
		return (bool) current_user_can( $this->capability );
	}

	/**
	 * URL of one tab.
	 */
	public function url( string $tab = '' ): string {
		if ( '' === $tab ) {
			return $this->page_url;
		}

		$separator = str_contains( $this->page_url, '?' ) ? '&' : '?';

		return $this->page_url . $separator . self::TAB_ARG . '=' . rawurlencode( $tab );
	}

	/**
	 * Tab requested by a request, or the panel.
	 *
	 * @param array<string, mixed> $request Submitted or query values.
	 */
	public static function requested_tab( array $request ): string {
		$tab = $request[ self::TAB_ARG ] ?? '';

		if ( ! is_string( $tab ) ) {
			return Schema::TAB_PANEL;
		}

		$tab = sanitize_key( $tab );

		return array_key_exists( $tab, Schema::tabs() ) ? $tab : Schema::TAB_PANEL;
	}

	/**
	 * The whole screen.
	 *
	 * @param string               $tab     Tab to paint.
	 * @param array<string, mixed> $context Runtime data, documented in the README.
	 */
	public function render( string $tab, array $context = array() ): string {
		$tab   = array_key_exists( $tab, Schema::tabs() ) ? $tab : Schema::TAB_PANEL;
		$html  = '<div class="wrap we-cache-admin">';
		$html .= '<h1>' . esc_html__( 'We Cache', 'we-cache' ) . '</h1>';

		$network = isset( $context['network_notice'] ) ? (string) $context['network_notice'] : '';

		if ( '' !== $network ) {
			$html .= '<div class="notice notice-error"><p><strong>' . esc_html( $network ) . '</strong></p></div>';
		}

		if ( ! $this->can_manage() ) {
			return $html . '<div class="notice notice-error"><p>' . esc_html__( 'Sin permisos para administrar la cache de este sitio.', 'we-cache' ) . '</p></div></div>';
		}

		$html .= $this->notices_html();
		$html .= $this->tabs_html( $tab );
		$html .= $this->content_html( $tab, $context );

		return $html . '</div>';
	}

	/**
	 * Pending notices, drained so they are shown once.
	 */
	private function notices_html(): string {
		$html = '';

		foreach ( $this->notices->take() as $notice ) {
			$class = 'error' === $notice['type'] ? 'notice-error' : 'notice-' . $notice['type'];

			$html .= '<div class="notice ' . esc_attr( $class ) . ' is-dismissible"><p>' . esc_html( $notice['message'] ) . '</p></div>';
		}

		return $html;
	}

	/**
	 * The tab navigation.
	 */
	private function tabs_html( string $current ): string {
		$html = '<nav class="nav-tab-wrapper wp-clearfix" aria-label="' . esc_attr__( 'Pestañas de We Cache', 'we-cache' ) . '">';

		foreach ( Schema::tabs() as $tab => $definition ) {
			$class = $tab === $current ? 'nav-tab nav-tab-active' : 'nav-tab';

			$html .= sprintf(
				'<a class="%1$s" href="%2$s">%3$s</a>',
				esc_attr( $class ),
				esc_url( $this->url( $tab ) ),
				esc_html( $definition['label'] )
			);
		}

		return $html . '</nav>';
	}

	/**
	 * @param array<string, mixed> $context Runtime data.
	 */
	private function content_html( string $tab, array $context ): string {
		$tabs        = Schema::tabs();
		$description = $tabs[ $tab ]['description'] ?? '';
		$html        = '<p class="we-cache-tab-description">' . esc_html( $description ) . '</p>';

		switch ( $tab ) {
			case Schema::TAB_PANEL:
				return $html . $this->panel_html( $context );
			case Schema::TAB_DIAGNOSTICS:
				return $html . $this->diagnostics_html( $context );
			case Schema::TAB_TOOLS:
				return $html . $this->tools_html( $context );
		}

		return $html . $this->settings_html( $tab );
	}

	// -------------------------------------------------------------------------
	// Settings tabs.
	// -------------------------------------------------------------------------

	/**
	 * The form of one settings tab.
	 */
	private function settings_html( string $tab ): string {
		$fields = Schema::fields_for_tab( $tab );

		if ( array() === $fields ) {
			return '<p>' . esc_html__( 'Esta pestaña no tiene ajustes que guardar.', 'we-cache' ) . '</p>';
		}

		$values = array();

		foreach ( Schema::groups_for_tab( $tab ) as $group ) {
			$values[ $group ] = $this->settings->values( $group );
		}

		$html  = $this->form_open( Actions::OP_SAVE, array( Actions::FIELD_TAB => $tab ) );
		$html .= '<table class="form-table" role="presentation"><tbody>';

		foreach ( $fields as $field ) {
			if ( $field->hidden() ) {
				continue;
			}

			$html .= $this->field_html( $field, Schema::get_path( $values[ $field->group() ] ?? array(), $field->path() ) );
		}

		$html .= '</tbody></table>';
		$html .= '<p class="submit"><button type="submit" class="button button-primary">' . esc_html__( 'Guardar cambios', 'we-cache' ) . '</button></p>';
		$html .= $this->form_close();

		return $html;
	}

	/**
	 * One table row: label, control, help and risk indicator.
	 *
	 * @param Field $field Field definition.
	 * @param mixed $value Current value.
	 */
	private function field_html( Field $field, $value ): string {
		$id    = $field->input_name();
		$label = '<label for="' . esc_attr( $id ) . '">' . esc_html( $field->label() ) . '</label>';

		$html  = '<tr><th scope="row">' . $label . '</th><td>';
		$html .= $this->control_html( $field, $id, $value );
		$html .= '<p class="description">' . esc_html( $field->help() ) . '</p>';
		$html .= sprintf(
			'<p class="description we-cache-risk we-cache-risk--%1$s">%2$s</p>',
			esc_attr( $field->risk() ),
			esc_html( Schema::risk_label( $field->risk() ) )
		);

		return $html . '</td></tr>';
	}

	/**
	 * The control that matches the field type.
	 *
	 * @param Field $field Field definition.
	 * @param string $id    Control id.
	 * @param mixed  $value Current value.
	 */
	private function control_html( Field $field, string $id, $value ): string {
		$name = esc_attr( $id );

		switch ( $field->type() ) {
			case Field::TYPE_BOOL:
				return sprintf(
					'<input type="checkbox" id="%1$s" name="%1$s" value="1"%2$s />',
					$name,
					$value ? ' checked="checked"' : ''
				);

			case Field::TYPE_INT:
				$min = $field->min();
				$max = $field->max();

				return sprintf(
					'<input type="number" step="1" class="small-text" id="%1$s" name="%1$s" value="%2$s"%3$s%4$s />',
					$name,
					esc_attr( (string) (int) $value ),
					null === $min ? '' : ' min="' . esc_attr( (string) $min ) . '"',
					null === $max ? '' : ' max="' . esc_attr( (string) $max ) . '"'
				);

			case Field::TYPE_CHOICE:
				$html = '<select id="' . $name . '" name="' . $name . '">';

				foreach ( $field->choices() as $choice => $choice_label ) {
					$html .= sprintf(
						'<option value="%1$s"%2$s>%3$s</option>',
						esc_attr( (string) $choice ),
						(string) $value === (string) $choice ? ' selected="selected"' : '',
						esc_html( $choice_label )
					);
				}

				return $html . '</select>';

			case Field::TYPE_TEXTAREA:
				return sprintf(
					'<textarea id="%1$s" name="%1$s" rows="8" class="large-text code">%2$s</textarea>',
					$name,
					esc_textarea( (string) $value )
				);

			case Field::TYPE_STRINGS:
			case Field::TYPE_TOKENS:
			case Field::TYPE_LIST:
			case Field::TYPE_URLS:
			case Field::TYPE_HOSTS:
			case Field::TYPE_CLASSES:
				$items = is_array( $value ) ? array_map( 'strval', $value ) : array();

				return sprintf(
					'<textarea id="%1$s" name="%1$s" rows="5" class="large-text code">%2$s</textarea>',
					$name,
					esc_textarea( implode( "\n", $items ) )
				);
		}

		return sprintf(
			'<input type="text" class="regular-text" id="%1$s" name="%1$s" value="%2$s" />',
			$name,
			esc_attr( (string) $value )
		);
	}

	// -------------------------------------------------------------------------
	// Panel.
	// -------------------------------------------------------------------------

	/**
	 * @param array<string, mixed> $context Runtime data.
	 */
	private function panel_html( array $context ): string {
		$panel    = is_array( $context['panel'] ?? null ) ? $context['panel'] : array();
		$state    = is_array( $panel['state'] ?? null ) ? $panel['state'] : array();
		$engine   = is_array( $panel['engine'] ?? null ) ? $panel['engine'] : array();
		$dropin   = is_array( $panel['dropin'] ?? null ) ? $panel['dropin'] : array();
		$blocking = (int) ( $panel['blocking'] ?? 0 );
		$unknown  = (int) ( $panel['unknown'] ?? 0 );

		$label   = (string) ( $state['label'] ?? __( 'sin datos del motor', 'we-cache' ) );
		$message = (string) ( $state['message'] ?? '' );

		$html  = '<h2>' . esc_html__( 'Estado', 'we-cache' ) . '</h2>';
		$html .= '<p><strong>' . esc_html( $label ) . '</strong>';

		if ( '' !== $message ) {
			$html .= ' — ' . esc_html( $message );
		}

		$html .= '</p>';

		if ( $blocking > 0 ) {
			$html .= sprintf(
				'<div class="notice notice-warning inline"><p>%s</p></div>',
				esc_html(
					sprintf(
						/* translators: %d: number of environment requirements that are not met. */
						_n( '%d requisito del entorno sin cumplir: el motor no se puede activar hasta resolverlo.', '%d requisitos del entorno sin cumplir: el motor no se puede activar hasta resolverlos.', $blocking, 'we-cache' ),
						$blocking
					)
				)
			);
		} else {
			$html .= '<div class="notice notice-success inline"><p>' . esc_html__( 'Todos los requisitos del motor están cumplidos.', 'we-cache' ) . '</p></div>';
		}

		if ( $unknown > 0 ) {
			$html .= sprintf(
				'<div class="notice notice-info inline"><p>%s</p></div>',
				esc_html(
					sprintf(
						/* translators: %d: number of checks nobody could verify. */
						_n( '%d comprobación no se pudo verificar y no cuenta como aprobada.', '%d comprobaciones no se pudieron verificar y no cuentan como aprobadas.', $unknown, 'we-cache' ),
						$unknown
					)
				)
			);
		}

		$html .= '<h2>' . esc_html__( 'Motor', 'we-cache' ) . '</h2>';
		$html .= '<table class="widefat striped we-cache-summary"><tbody>';
		$html .= '<tr><td><strong>' . esc_html__( 'Páginas guardadas', 'we-cache' ) . '</strong></td><td>' . esc_html( (string) (int) ( $engine['pages'] ?? 0 ) ) . '</td></tr>';
		$html .= '<tr><td><strong>' . esc_html__( 'Tamaño en disco', 'we-cache' ) . '</strong></td><td>' . esc_html( self::human_size( (int) ( $engine['bytes'] ?? 0 ) ) ) . '</td></tr>';
		$html .= '<tr><td><strong>' . esc_html__( 'Generación', 'we-cache' ) . '</strong></td><td>' . esc_html( (string) (int) ( $engine['generation'] ?? 0 ) ) . '</td></tr>';
		$html .= '<tr><td><strong>' . esc_html__( 'Drop-in', 'we-cache' ) . '</strong></td><td>' . esc_html( $this->dropin_label( $dropin ) ) . '</td></tr>';
		$html .= '</tbody></table>';

		$html .= '<h2>' . esc_html__( 'Acciones', 'we-cache' ) . '</h2>';
		$html .= '<div class="we-cache-actions">';

		if ( ! empty( $dropin['ours'] ) ) {
			$html .= $this->action_form_html( Actions::OP_REMOVE_DROPIN, __( 'Quitar drop-in', 'we-cache' ), $context, __( '¿Quitar el drop-in? El motor deja de cargarse y ninguna página se sirve desde cache.', 'we-cache' ) );
		} else {
			$html .= $this->action_form_html( Actions::OP_INSTALL_DROPIN, __( 'Instalar drop-in', 'we-cache' ), $context );
		}

		if ( ! empty( $dropin['exists'] ) && empty( $dropin['ours'] ) ) {
			$owner = (string) ( $dropin['owner'] ?? '' );
			$html .= $this->action_form_html(
				Actions::OP_REPLACE_DROPIN,
				__( 'Reemplazar el drop-in de otro plugin', 'we-cache' ),
				$context,
				sprintf(
					/* translators: %s: name of the plugin that owns the drop-in. */
					__( '¿Reemplazar el drop-in de %s? Ese plugin deja de cachear.', 'we-cache' ),
					'' === $owner ? __( 'otro plugin', 'we-cache' ) : $owner
				)
			);
		}

		if ( ! empty( $engine['enabled'] ) ) {
			$html .= $this->action_form_html( Actions::OP_DISABLE, __( 'Desactivar y volver a solo-log', 'we-cache' ), $context );
		} elseif ( $blocking > 0 ) {
			$html .= sprintf(
				'<button type="button" class="button" disabled="disabled" aria-disabled="true">%s</button>',
				esc_html(
					sprintf(
						/* translators: %d: number of environment requirements that are not met. */
						__( 'Activar el motor (bloqueado: %d requisito sin cumplir)', 'we-cache' ),
						$blocking
					)
				)
			);
		} else {
			$html .= $this->action_form_html( Actions::OP_ENABLE, __( 'Activar el motor', 'we-cache' ), $context );
		}

		$html .= $this->action_form_html(
			Actions::OP_PURGE,
			__( 'Invalidar toda la cache', 'we-cache' ),
			$context,
			__( '¿Invalidar toda la cache? Las páginas se vuelven a generar en la próxima visita.', 'we-cache' )
		);

		$html .= '</div>';

		return $html;
	}

	/**
	 * @param array<string, mixed> $dropin Drop-in status.
	 */
	private function dropin_label( array $dropin ): string {
		if ( empty( $dropin['exists'] ) ) {
			return __( 'no instalado', 'we-cache' );
		}

		if ( ! empty( $dropin['ours'] ) ) {
			return __( 'instalado por este plugin', 'we-cache' );
		}

		$owner = (string) ( $dropin['owner'] ?? '' );

		return sprintf(
			/* translators: %s: plugin that owns advanced-cache.php. */
			__( 'administrado por %s', 'we-cache' ),
			'' === $owner ? __( 'otro plugin', 'we-cache' ) : $owner
		);
	}

	// -------------------------------------------------------------------------
	// Diagnostics.
	// -------------------------------------------------------------------------

	/**
	 * @param array<string, mixed> $context Runtime data.
	 */
	private function diagnostics_html( array $context ): string {
		$rows  = is_array( $context['diagnostics'] ?? null ) ? $context['diagnostics'] : array();
		$stats = is_array( $context['stats'] ?? null ) ? $context['stats'] : array();
		$log   = is_array( $context['log'] ?? null ) ? $context['log'] : array();

		$html  = '<h2>' . esc_html__( 'Requisitos del entorno', 'we-cache' ) . '</h2>';
		$html .= '<table class="widefat striped"><thead><tr>';
		$html .= '<th scope="col">' . esc_html__( 'Requisito', 'we-cache' ) . '</th>';
		$html .= '<th scope="col">' . esc_html__( 'Valor', 'we-cache' ) . '</th>';
		$html .= '<th scope="col">' . esc_html__( 'Estado', 'we-cache' ) . '</th>';
		$html .= '<th scope="col">' . esc_html__( 'Qué significa', 'we-cache' ) . '</th>';
		$html .= '</tr></thead><tbody>';

		if ( array() === $rows ) {
			$html .= '<tr><td colspan="4">' . esc_html__( 'No hay comprobaciones cargadas.', 'we-cache' ) . '</td></tr>';
		}

		$painted = 0;

		foreach ( $rows as $row ) {
			if ( ++$painted > self::MAX_DIAGNOSTIC_ROWS ) {
				$html .= '<tr><td colspan="4">' . esc_html__( 'La lista se cortó: usá «wp we-cache diagnose» para verla completa.', 'we-cache' ) . '</td></tr>';
				break;
			}

			if ( ! is_array( $row ) ) {
				continue;
			}

			$status = (string) ( $row['status'] ?? 'unknown' );

			$html .= '<tr>';
			$html .= '<td><strong>' . esc_html( (string) ( $row['label'] ?? '' ) ) . '</strong></td>';
			$html .= '<td><code>' . esc_html( (string) ( $row['value'] ?? '' ) ) . '</code></td>';
			$html .= '<td class="we-cache-status we-cache-status--' . esc_attr( $status ) . '">' . esc_html( self::status_label( $status ) ) . '</td>';
			$html .= '<td>' . esc_html( (string) ( $row['hint'] ?? '' ) ) . '</td>';
			$html .= '</tr>';
		}

		$html .= '</tbody></table>';

		// G5.1/G5.2: a host that does not read `.htaccess` (nginx, ALB, CloudFront)
		// gets the rules here, ready to copy. The plugin never writes a server config
		// of its own, so this is the whole delivery path for those hosts.
		$snippets = is_array( $context['snippets'] ?? null ) ? $context['snippets'] : array();

		if ( array() !== $snippets ) {
			$html .= '<h2>' . esc_html__( 'Reglas para nginx y CDN', 'we-cache' ) . '</h2>';
			$html .= '<p>' . esc_html__( 'Tu servidor puede no leer .htaccess. Copiá el bloque que corresponda en la configuración del servidor: el plugin no la escribe por vos.', 'we-cache' ) . '</p>';

			foreach ( $snippets as $snippet ) {
				if ( ! is_array( $snippet ) ) {
					continue;
				}

				$html .= '<h3>' . esc_html( (string) ( $snippet['label'] ?? '' ) ) . '</h3>';
				$html .= '<p class="description">' . esc_html( (string) ( $snippet['note'] ?? '' ) ) . '</p>';
				$html .= '<pre class="we-cache-snippet"><code>' . esc_html( (string) ( $snippet['code'] ?? '' ) ) . '</code></pre>';
			}
		}

		$html .= '<h2>' . esc_html__( 'Contadores de la última ventana', 'we-cache' ) . '</h2>';

		if ( empty( $stats['readable'] ) ) {
			$html .= '<p>' . esc_html__( 'Todavía no hay contadores: el motor los escribe desde la primera visita que decide algo.', 'we-cache' ) . '</p>';
		} else {
			$html .= '<table class="widefat striped we-cache-summary"><tbody>';
			$html .= '<tr><td><strong>' . esc_html__( 'Servidas desde cache', 'we-cache' ) . '</strong></td><td>' . esc_html( (string) (int) ( $stats['hit'] ?? 0 ) ) . '</td></tr>';
			$html .= '<tr><td><strong>' . esc_html__( 'Generadas por WordPress', 'we-cache' ) . '</strong></td><td>' . esc_html( (string) (int) ( $stats['miss'] ?? 0 ) ) . '</td></tr>';
			$html .= '<tr><td><strong>' . esc_html__( 'Tasa de acierto', 'we-cache' ) . '</strong></td><td>' . esc_html( (string) ( $stats['rate'] ?? 0 ) . ' %' ) . '</td></tr>';
			$html .= '<tr><td><strong>' . esc_html__( 'Contando desde', 'we-cache' ) . '</strong></td><td>' . esc_html( (string) ( $stats['since'] ?? '' ) ) . '</td></tr>';
			$html .= '</tbody></table>';

			$bypass = is_array( $stats['bypass'] ?? null ) ? $stats['bypass'] : array();

			if ( array() !== $bypass ) {
				$html .= '<h3>' . esc_html__( 'Motivos por los que no se cacheó', 'we-cache' ) . '</h3>';
				$html .= '<table class="widefat striped we-cache-summary"><tbody>';

				foreach ( $bypass as $reason => $count ) {
					$html .= '<tr><td>' . esc_html( (string) $reason ) . '</td><td>' . esc_html( (string) (int) $count ) . '</td></tr>';
				}

				$html .= '</tbody></table>';
			}
		}

		$html .= '<h2>' . esc_html__( 'Registro de decisiones', 'we-cache' ) . '</h2>';

		if ( array() === $log ) {
			$html .= '<p>' . esc_html__( 'No hay registros. El registro está apagado o nadie visitó el sitio desde que se encendió.', 'we-cache' ) . '</p>';
		} else {
			$html .= '<pre class="we-cache-log">';

			$painted = 0;

			foreach ( $log as $line ) {
				if ( ++$painted > self::MAX_LOG_LINES ) {
					break;
				}

				$html .= esc_html( (string) $line ) . "\n";
			}

			$html .= '</pre>';
		}

		$note = isset( $context['log_note'] ) ? (string) $context['log_note'] : '';

		if ( '' !== $note ) {
			$html .= '<p class="description">' . esc_html( $note ) . '</p>';
		}

		return $html;
	}

	/**
	 * Spanish label of a diagnostics status.
	 *
	 * @param string $status `ok`, `warn`, `fail` or `unknown`.
	 */
	private static function status_label( string $status ): string {
		$labels = array(
			'ok'      => __( 'OK', 'we-cache' ),
			'warn'    => __( 'Atención', 'we-cache' ),
			'fail'    => __( 'Falta', 'we-cache' ),
			'unknown' => __( 'No verificable', 'we-cache' ),
		);

		return $labels[ $status ] ?? __( 'No verificable', 'we-cache' );
	}

	// -------------------------------------------------------------------------
	// Tools.
	// -------------------------------------------------------------------------

	/**
	 * @param array<string, mixed> $context Runtime data.
	 */
	private function tools_html( array $context ): string {
		$html  = '<h2>' . esc_html__( 'Exportar ajustes', 'we-cache' ) . '</h2>';
		$html .= '<p>' . esc_html__( 'Descarga un archivo JSON con todos los ajustes de este sitio. Sirve para copiar la configuración a otro sitio o para guardarla antes de un cambio grande.', 'we-cache' ) . '</p>';

		$export_url = isset( $context['export_url'] ) ? (string) $context['export_url'] : '';

		if ( '' !== $export_url ) {
			$html .= '<p><a class="button" href="' . esc_url( $export_url ) . '">' . esc_html__( 'Descargar los ajustes', 'we-cache' ) . '</a></p>';
		} else {
			$html .= '<p class="description">' . esc_html__( 'La descarga no está disponible en esta instalación: usá «wp we-cache config get» desde la línea de comandos.', 'we-cache' ) . '</p>';
		}

		$html .= '<h2>' . esc_html__( 'Importar ajustes', 'we-cache' ) . '</h2>';
		$html .= '<p>' . esc_html__( 'Pegá el contenido del archivo JSON. Se valida contra el esquema del plugin: si trae claves que este plugin no conoce o supera los 64 KB, no se importa nada.', 'we-cache' ) . '</p>';
		$html .= $this->form_open( Actions::OP_IMPORT );
		$html .= '<p><textarea name="' . esc_attr( Actions::FIELD_JSON ) . '" rows="10" class="large-text code" aria-label="' . esc_attr__( 'Contenido del archivo de ajustes', 'we-cache' ) . '"></textarea></p>';
		$html .= '<p class="submit">' . $this->submit_html(
			__( 'Importar', 'we-cache' ),
			__( '¿Importar estos ajustes? Se reemplazan los valores actuales del archivo y se invalida la cache.', 'we-cache' ),
			'button-secondary'
		) . '</p>';
		$html .= $this->form_close();

		$html .= '<h2>' . esc_html__( 'Restablecer', 'we-cache' ) . '</h2>';
		$html .= '<p>' . esc_html__( 'Vuelve todos los ajustes a su valor por defecto, que es el lado seguro de cada opción. No borra las páginas guardadas hasta que se purgue la cache.', 'we-cache' ) . '</p>';

		return $html . $this->action_form_html(
			Actions::OP_RESET,
			__( 'Restablecer los valores por defecto', 'we-cache' ),
			$context,
			__( '¿Restablecer todos los ajustes? Se pierden los valores actuales.', 'we-cache' )
		);
	}

	// -------------------------------------------------------------------------
	// Forms.
	// -------------------------------------------------------------------------

	/**
	 * A button form for one operation, if the operation is available.
	 *
	 * @param string               $operation Operation name.
	 * @param string               $label     Button label.
	 * @param array<string, mixed> $context   Runtime data (for the operations list).
	 * @param string               $confirm   Confirmation text; empty for a safe action.
	 */
	private function action_form_html( string $operation, string $label, array $context, string $confirm = '' ): string {
		if ( ! $this->is_available( $operation, $context ) ) {
			return '';
		}

		return $this->form_open( $operation, array(), $this->is_destructive( $operation, $context ) )
			. $this->submit_html( $label, $confirm )
			. $this->form_close();
	}

	/**
	 * Whether a rendered operation has to carry the confirmation field.
	 *
	 * `Actions::DESTRUCTIVE` covers the built-ins; `$context['destructive']` lets
	 * the integration flag its own operations (a proxy flush, for example), so a
	 * registered destructive button is never painted without the field the server
	 * checks.
	 *
	 * @param string               $operation Operation name.
	 * @param array<string, mixed> $context   Runtime data.
	 */
	private function is_destructive( string $operation, array $context ): bool {
		if ( in_array( $operation, Actions::DESTRUCTIVE, true ) ) {
			return true;
		}

		$flagged = $context['destructive'] ?? array();

		return is_array( $flagged ) && in_array( $operation, array_map( 'strval', $flagged ), true );
	}

	/**
	 * Open a form with its own nonce and, for destructive operations, the
	 * confirmation field the server checks.
	 *
	 * Returns an empty string when the current user cannot manage the screen:
	 * no capability, no form, not even a disabled one.
	 *
	 * @param string                $operation   Operation name.
	 * @param array<string, string> $hidden      Extra hidden fields.
	 * @param bool                  $destructive Whether the operation needs the confirmation field.
	 */
	private function form_open( string $operation, array $hidden = array(), bool $destructive = false ): string {
		if ( ! $this->can_manage() ) {
			return '';
		}

		$destructive = $destructive || in_array( $operation, Actions::DESTRUCTIVE, true );

		$html  = '<form method="post" action="' . esc_url( $this->form_url ) . '" class="we-cache-form">';
		$html .= '<input type="hidden" name="action" value="' . esc_attr( $this->form_action ) . '" />';
		$html .= '<input type="hidden" name="' . esc_attr( Actions::FIELD_OPERATION ) . '" value="' . esc_attr( $operation ) . '" />';

		foreach ( $hidden as $name => $value ) {
			$html .= '<input type="hidden" name="' . esc_attr( (string) $name ) . '" value="' . esc_attr( (string) $value ) . '" />';
		}

		if ( $destructive ) {
			$html .= '<input type="hidden" name="' . esc_attr( Actions::FIELD_CONFIRM ) . '" value="' . esc_attr( $operation ) . '" />';
		}

		$tab = (string) ( $hidden[ Actions::FIELD_TAB ] ?? '' );

		return $html . $this->nonce_field( $operation, $tab );
	}

	/**
	 * The submit button of a form, with the browser confirmation when needed.
	 *
	 * @param string $label       Button label.
	 * @param string $confirm     Confirmation text; empty for a safe action.
	 * @param string $extra_class Extra button class.
	 */
	private function submit_html( string $label, string $confirm = '', string $extra_class = '' ): string {
		$classes = 'button' . ( '' === $extra_class ? '' : ' ' . $extra_class );

		if ( '' === $confirm ) {
			return '<button type="submit" class="' . esc_attr( $classes ) . '">' . esc_html( $label ) . '</button>';
		}

		return '<button type="submit" class="' . esc_attr( $classes ) . '" onclick="return confirm(\'' . esc_js( $confirm ) . '\')">' . esc_html( $label ) . '</button>';
	}

	/**
	 * Close the form opened by `form_open()`.
	 */
	private function form_close(): string {
		return '</form>';
	}

	/**
	 * The hidden nonce input of a form.
	 *
	 * @param string $operation Operation name.
	 * @param string $tab       Tab whose nonce is needed for the settings form.
	 */
	private function nonce_field( string $operation, string $tab = '' ): string {
		ob_start();
		wp_nonce_field( Actions::nonce_action( $operation, $tab ), Actions::FIELD_NONCE, false, true );

		return (string) ob_get_clean();
	}

	/**
	 * Whether an operation exists on this install.
	 *
	 * @param string               $operation Operation name.
	 * @param array<string, mixed> $context   Runtime data.
	 */
	private function is_available( string $operation, array $context ): bool {
		$operations = $context['operations'] ?? null;

		if ( ! is_array( $operations ) ) {
			return in_array( $operation, Actions::BUILT_IN, true );
		}

		return in_array( $operation, array_map( 'strval', $operations ), true );
	}

	/**
	 * Bytes as a short Spanish size.
	 */
	public static function human_size( int $bytes ): string {
		if ( $bytes < 1024 ) {
			return $bytes . ' B';
		}

		$units = array( 'KB', 'MB', 'GB', 'TB' );
		$last  = count( $units ) - 1;
		$value = $bytes / 1024;
		$unit  = 0;

		while ( $value >= 1024 && $unit < $last ) {
			$value /= 1024;
			++$unit;
		}

		return number_format( $value, $value < 10 ? 1 : 0 ) . ' ' . $units[ $unit ];
	}
}
