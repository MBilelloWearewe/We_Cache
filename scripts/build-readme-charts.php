<?php
/**
 * Genera los gráficos SVG del README público de GitHub.
 *
 * Entrada:  docs/github/data/performance.json
 * Salida:   docs/github/assets/*.svg
 *
 * El JSON es la única fuente de verdad. Agregar un escenario nuevo (por
 * ejemplo una medición de WP Rocket) es agregar su etiqueta y su color en
 * `escenarios`, sus números en cada sitio y, si hace falta, un gráfico en
 * `graficos`; después se vuelve a correr este script. Ningún número está
 * escrito en el código.
 *
 * Uso:
 *
 *   php scripts/build-readme-charts.php            # escribe los SVG
 *   php scripts/build-readme-charts.php --check     # verifica sin escribir
 *
 * Cada SVG se valida como XML (DOMDocument) antes de escribirse, así que un
 * gráfico mal armado nunca llega al repositorio.
 *
 * @package WeCache
 */

declare( strict_types=1 );

$we_cache_root = dirname( __DIR__ );
$we_cache_data = $we_cache_root . '/docs/github/data/performance.json';
$we_cache_out  = $we_cache_root . '/docs/github/assets';

/**
 * Corta la ejecución con un mensaje de error.
 *
 * @param string $message Qué pasó.
 * @return void
 */
function we_cache_charts_fail( string $message ): void {
	fwrite( STDERR, 'Error: ' . $message . PHP_EOL );
	exit( 1 );
}

/**
 * Escapa texto para un documento XML.
 *
 * @param string $value Texto.
 * @return string Texto escapado.
 */
function we_cache_esc( string $value ): string {
	return htmlspecialchars( $value, ENT_QUOTES | ENT_XML1, 'UTF-8' );
}

/**
 * Recorta los decimales que no aportan a un atributo SVG.
 *
 * @param float $value Número.
 * @return string Número sin ceros de cola.
 */
function we_cache_round( float $value ): string {
	$text = number_format( $value, 2, '.', '' );
	$text = rtrim( rtrim( $text, '0' ), '.' );
	return '' === $text ? '0' : $text;
}

/**
 * Formatea un número con coma decimal, como se escribe en español.
 *
 * @param float $value    Número.
 * @param int   $decimals Decimales.
 * @return string Número formateado.
 */
function we_cache_num( float $value, int $decimals ): string {
	return number_format( $value, $decimals, ',', '' );
}

/**
 * Formatea el valor de una métrica según el formato declarado en el JSON.
 *
 * @param float  $value  Número.
 * @param string $format entero | segundos1 | milisegundos | decimal3.
 * @return string Etiqueta que se imprime sobre la barra.
 */
function we_cache_format_value( float $value, string $format ): string {
	switch ( $format ) {
		case 'segundos1':
			return we_cache_num( $value, 1 ) . ' s';
		case 'milisegundos':
			return (string) (int) round( $value ) . ' ms';
		case 'decimal3':
			return we_cache_num( $value, 3 );
		case 'entero':
		default:
			return (string) (int) round( $value );
	}
}

/**
 * Ancho aproximado de un texto: no hay fuentes externas, así que se estima con
 * el tamaño de la tipografía del sistema. Sobrestimar un poco es preferible a
 * que un número se salga de la tarjeta.
 *
 * @param string $text Texto.
 * @param float  $size Tamaño en px.
 * @return float Ancho estimado en px.
 */
function we_cache_text_width( string $text, float $size ): float {
	$length = function_exists( 'mb_strlen' ) ? mb_strlen( $text, 'UTF-8' ) : strlen( $text );
	return $length * $size * 0.58;
}

/**
 * Recorre una ruta con puntos (`psi.we_cache.mobile.score`) dentro de un sitio.
 *
 * @param array  $site Sitio del JSON.
 * @param string $path Ruta.
 * @return mixed Valor, o null si no existe.
 */
function we_cache_resolve( array $site, string $path ) {
	$cursor = $site;
	foreach ( explode( '.', $path ) as $segment ) {
		if ( ! is_array( $cursor ) || ! array_key_exists( $segment, $cursor ) ) {
			return null;
		}
		$cursor = $cursor[ $segment ];
	}
	return $cursor;
}

/**
 * Techo redondo para el eje de un gráfico: 19 → 20, 330 → 350, 855 → 900.
 *
 * @param float $value Valor máximo de los datos.
 * @return float Máximo del eje.
 */
function we_cache_nice_max( float $value ): float {
	if ( $value <= 0 ) {
		return 1.0;
	}
	if ( $value <= 10 ) {
		return (float) ceil( $value );
	}
	$base = pow( 10, floor( log10( $value ) ) );
	$step = $base / 2;
	return (float) ( ceil( $value / $step ) * $step );
}

/**
 * Un `<text>` del SVG.
 *
 * @param float  $x      Coordenada x.
 * @param float  $y      Coordenada y (línea base).
 * @param float  $size   Tamaño.
 * @param int    $weight Grosor.
 * @param string $fill   Color.
 * @param string $text   Contenido.
 * @param string $anchor start | middle | end.
 * @return string Elemento SVG.
 */
function we_cache_text( float $x, float $y, float $size, int $weight, string $fill, string $text, string $anchor = 'start' ): string {
	return sprintf(
		'<text x="%s" y="%s" font-size="%s" font-weight="%d" fill="%s" text-anchor="%s">%s</text>',
		we_cache_round( $x ),
		we_cache_round( $y ),
		we_cache_round( $size ),
		$weight,
		$fill,
		$anchor,
		we_cache_esc( $text )
	);
}

/**
 * Gráfico de barras horizontales, una fila por escenario y un bloque por sitio.
 *
 * @param array $spec Definición del gráfico (JSON `graficos`).
 * @param array $data Documento completo.
 * @return string SVG.
 */
function we_cache_bar_chart( array $spec, array $data ): string {
	$scenarios = $data['escenarios'];
	$type      = isset( $spec['tipo'] ) ? $spec['tipo'] : 'valor';
	$format    = isset( $spec['formato'] ) ? $spec['formato'] : 'entero';
	$suffix    = isset( $spec['sufijo'] ) ? $spec['sufijo'] : '';

	$groups    = array();
	$max_value = 0.0;
	$used      = array();

	foreach ( $data['sitios'] as $site ) {
		$rows = array();
		foreach ( $scenarios as $key => $scenario ) {
			$path  = str_replace( '{escenario}', (string) $key, $spec['metrica'] );
			$value = we_cache_resolve( $site, $path );
			if ( null === $value ) {
				continue;
			}
			if ( 'rango' === $type ) {
				if ( ! is_array( $value ) || ! isset( $value['min'], $value['max'] ) ) {
					we_cache_charts_fail( 'El rango de "' . $site['nombre'] . '" / ' . $key . ' no tiene min y max.' );
				}
				$min = (float) $value['min'];
				$max = (float) $value['max'];
				if ( $min === $max ) {
					$text = ( ! empty( $value['aprox'] ) ? '~' : '' ) . (string) (int) $min . $suffix;
				} else {
					$text = (string) (int) $min . '–' . (string) (int) $max . $suffix;
				}
				$bar = $max;
			} else {
				if ( ! is_numeric( $value ) ) {
					we_cache_charts_fail( 'La métrica "' . $path . '" de "' . $site['nombre'] . '" no es un número.' );
				}
				$bar  = (float) $value;
				$text = we_cache_format_value( $bar, $format ) . $suffix;
			}
			$max_value    = max( $max_value, $bar );
			$used[ $key ] = true;
			$rows[]       = array(
				'label' => $scenario['etiqueta'],
				'color' => $scenario['color'],
				'value' => $bar,
				'text'  => $text,
			);
		}
		if ( $rows ) {
			$groups[] = array(
				'name'    => $site['nombre'],
				'context' => $site['contexto'],
				'rows'    => $rows,
			);
		}
	}

	if ( ! $groups ) {
		we_cache_charts_fail( 'El gráfico "' . $spec['titulo'] . '" no tiene datos.' );
	}

	$axis_max = ( ! isset( $spec['max'] ) || 'auto' === $spec['max'] )
		? we_cache_nice_max( $max_value )
		: (float) $spec['max'];

	$width  = 880;
	$pad    = 28;
	$labelX = 246;
	$barX   = 258;
	$barMax = 440;
	$rowH   = 34;
	$barH   = 18;

	$body = '';
	$y    = 100;

	foreach ( $groups as $group ) {
		$body .= we_cache_text( $pad, $y, 13, 700, '#0f172a', $group['name'] ) . "\n";
		$body .= we_cache_text( $pad, $y + 17, 11, 400, '#64748b', $group['context'] ) . "\n";
		$rowY  = $y + 32;
		foreach ( $group['rows'] as $row ) {
			$barW = $axis_max > 0 ? min( (float) $barMax, ( $row['value'] / $axis_max ) * $barMax ) : 0.0;

			$body .= sprintf(
				'<rect x="%d" y="%s" width="%d" height="%d" rx="4" fill="#f1f5f9"/>',
				$barX,
				we_cache_round( $rowY ),
				$barMax,
				$barH
			) . "\n";
			if ( $barW > 0.5 ) {
				$body .= sprintf(
					'<rect x="%d" y="%s" width="%s" height="%d" rx="4" fill="%s"/>',
					$barX,
					we_cache_round( $rowY ),
					we_cache_round( $barW ),
					$barH,
					$row['color']
				) . "\n";
			}
			$body .= we_cache_text( $labelX, $rowY + 13, 11.5, 400, '#334155', $row['label'], 'end' ) . "\n";

			if ( $barW > we_cache_text_width( $row['text'], 11.5 ) + 20 ) {
				$body .= we_cache_text( $barX + $barW - 8, $rowY + 13, 11.5, 700, '#ffffff', $row['text'], 'end' ) . "\n";
			} else {
				$body .= we_cache_text( $barX + $barW + 8, $rowY + 13, 11.5, 700, '#0f172a', $row['text'], 'start' ) . "\n";
			}
			$rowY += $rowH;
		}
		$y = $rowY + 26;
	}

	$legendY = $y;
	$legend  = '';
	$x       = $pad;
	foreach ( $scenarios as $key => $scenario ) {
		if ( empty( $used[ $key ] ) ) {
			continue;
		}
		$legend .= sprintf(
			'<rect x="%s" y="%s" width="10" height="10" rx="2" fill="%s"/>',
			we_cache_round( $x ),
			we_cache_round( $legendY - 9 ),
			$scenario['color']
		) . "\n";
		$legend .= we_cache_text( $x + 15, $legendY, 10.5, 400, '#475569', $scenario['etiqueta'] ) . "\n";
		$x      += we_cache_text_width( $scenario['etiqueta'], 10.5 ) + 34;
	}

	$footerY = $legendY + 26;
	$height  = $footerY + 18;
	$footer  = we_cache_text( $pad, $footerY, 10.5, 400, '#64748b', $spec['pie'] ) . "\n";

	$svg  = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
	$svg .= '<svg xmlns="http://www.w3.org/2000/svg" width="' . $width . '" height="' . we_cache_round( $height ) . '" viewBox="0 0 ' . $width . ' ' . we_cache_round( $height ) . '" role="img" font-family="' . we_cache_esc( we_cache_font() ) . '">' . "\n";
	$svg .= '<title>' . we_cache_esc( $spec['titulo'] ) . '</title>' . "\n";
	$svg .= '<rect x="0.5" y="0.5" width="' . ( $width - 1 ) . '" height="' . we_cache_round( $height - 1 ) . '" rx="16" fill="#ffffff" stroke="#d8dee6" stroke-width="1"/>' . "\n";
	$svg .= we_cache_text( $pad, 40, 17, 700, '#0f172a', $spec['titulo'] ) . "\n";
	$svg .= we_cache_text( $pad, 62, 12, 400, '#475569', $spec['subtitulo'] ) . "\n";
	$svg .= sprintf( '<line x1="%d" y1="76" x2="%d" y2="76" stroke="#e2e8f0" stroke-width="1"/>', $pad, $width - $pad ) . "\n";
	$svg .= $body . $legend . $footer;
	$svg .= '</svg>' . "\n";

	return $svg;
}

/**
 * Tipografía del sistema: el SVG no carga fuentes externas ni scripts.
 *
 * @return string Lista de familias.
 */
function we_cache_font(): string {
	return "-apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, 'Helvetica Neue', Arial, sans-serif";
}

/**
 * Diagrama de flujo de "Cómo funciona": un acierto cuesta ~15 ms, un fallo
 * ~700–850 ms y la optimización corre una sola vez, al guardar.
 *
 * @param array $data Documento completo (se usan los colores de los escenarios).
 * @return string SVG.
 */
function we_cache_flow_chart( array $data ): string {
	$teal = isset( $data['escenarios']['we_cache']['color'] ) ? $data['escenarios']['we_cache']['color'] : '#0f766e';
	$gray = isset( $data['escenarios']['sin_cache']['color'] ) ? $data['escenarios']['sin_cache']['color'] : '#6b7280';

	$width  = 880;
	$height = 420;
	$pad    = 28;

	$box     = '<rect x="%s" y="%s" width="%s" height="%s" rx="10" fill="%s" stroke="%s" stroke-width="1.5"/>';
	$arrow   = '<line x1="%s" y1="%s" x2="%s" y2="%s" stroke="#64748b" stroke-width="1.5" marker-end="url(#arrow)"/>';
	$neutral = array( '#f8fafc', '#cbd5e1' );

	$body = '';

	// Visitante → servidor → drop-in.
	$body .= sprintf( $box, 28, 150, 118, 72, $neutral[0], $neutral[1] ) . "\n";
	$body .= we_cache_text( 87, 179, 12.5, 700, '#0f172a', 'Visitante', 'middle' ) . "\n";
	$body .= we_cache_text( 87, 197, 10.5, 400, '#475569', 'anónimo', 'middle' ) . "\n";

	$body .= sprintf( $box, 174, 150, 140, 72, $neutral[0], $neutral[1] ) . "\n";
	$body .= we_cache_text( 244, 179, 12.5, 700, '#0f172a', 'Servidor web', 'middle' ) . "\n";
	$body .= we_cache_text( 244, 197, 10.5, 400, '#475569', 'nginx · Apache', 'middle' ) . "\n";

	$body .= sprintf( $box, 344, 150, 168, 72, $neutral[0], $neutral[1] ) . "\n";
	$body .= we_cache_text( 428, 179, 12.5, 700, '#0f172a', 'Drop-in', 'middle' ) . "\n";
	$body .= we_cache_text( 428, 197, 10.5, 400, '#475569', 'advanced-cache.php', 'middle' ) . "\n";

	// Acierto: HTML ya optimizado en disco.
	$body .= sprintf( $box, 548, 104, 196, 68, '#ecfdf5', '#5eead4' ) . "\n";
	$body .= we_cache_text( 646, 132, 12.5, 700, '#0f172a', 'HIT · HTML en disco', 'middle' ) . "\n";
	$body .= we_cache_text( 646, 150, 10.5, 400, '#475569', 'ya optimizado', 'middle' ) . "\n";

	// Fallo: WordPress renderiza.
	$body .= sprintf( $box, 548, 232, 196, 68, $neutral[0], $neutral[1] ) . "\n";
	$body .= we_cache_text( 646, 260, 12.5, 700, '#0f172a', 'MISS', 'middle' ) . "\n";
	$body .= we_cache_text( 646, 278, 10.5, 400, '#475569', 'WordPress + base de datos', 'middle' ) . "\n";

	// Resultado de cada camino.
	$body .= sprintf( $box, 760, 104, 92, 68, $teal, $teal ) . "\n";
	$body .= we_cache_text( 806, 143, 13, 700, '#ffffff', '~15 ms', 'middle' ) . "\n";

	$body .= sprintf( $box, 760, 232, 92, 68, $gray, $gray ) . "\n";
	$body .= we_cache_text( 806, 271, 12, 700, '#ffffff', '~700–850 ms', 'middle' ) . "\n";

	// Flechas.
	$body .= sprintf( $arrow, 146, 186, 168, 186 ) . "\n";
	$body .= sprintf( $arrow, 314, 186, 338, 186 ) . "\n";
	$body .= sprintf( $arrow, 512, 174, 542, 142 ) . "\n";
	$body .= sprintf( $arrow, 512, 198, 542, 262 ) . "\n";
	$body .= sprintf( $arrow, 744, 138, 754, 138 ) . "\n";
	$body .= sprintf( $arrow, 744, 266, 754, 266 ) . "\n";
	$body .= sprintf( $arrow, 646, 228, 646, 178 ) . "\n";
	$body .= we_cache_text( 658, 205, 10.5, 700, $teal, 'se optimiza y se guarda una vez' ) . "\n";

	// Pie: las tres reglas del motor.
	$body .= '<rect x="28" y="330" width="824" height="72" rx="12" fill="#f0fdfa" stroke="#99f6e4" stroke-width="1.5"/>' . "\n";
	$body .= we_cache_text( 48, 356, 11.5, 400, '#0f172a', 'La optimización corre una sola vez, cuando la página se guarda: imagen LCP, CSS y JS, fuentes y terceros.' ) . "\n";
	$body .= we_cache_text( 48, 376, 11.5, 400, '#0f172a', 'La purga es por contenido: cuando algo cambia se invalida sólo lo que cambió, no el sitio entero.' ) . "\n";
	$body .= we_cache_text( 48, 396, 11.5, 400, '#0f172a', 'Ninguna visita recalcula el HTML que ya está guardado.' ) . "\n";

	$svg  = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
	$svg .= '<svg xmlns="http://www.w3.org/2000/svg" width="' . $width . '" height="' . $height . '" viewBox="0 0 ' . $width . ' ' . $height . '" role="img" font-family="' . we_cache_esc( we_cache_font() ) . '">' . "\n";
	$svg .= '<title>Cómo funciona We Cache</title>' . "\n";
	$svg .= '<defs><marker id="arrow" markerWidth="8" markerHeight="8" refX="7" refY="4" orient="auto"><path d="M0,0 L8,4 L0,8 z" fill="#64748b"/></marker></defs>' . "\n";
	$svg .= '<rect x="0.5" y="0.5" width="' . ( $width - 1 ) . '" height="' . ( $height - 1 ) . '" rx="16" fill="#ffffff" stroke="#d8dee6" stroke-width="1"/>' . "\n";
	$svg .= we_cache_text( $pad, 40, 17, 700, '#0f172a', 'Cómo funciona' ) . "\n";
	$svg .= we_cache_text( $pad, 62, 12, 400, '#475569', 'Una optimización por página, al guardarla. Después el HTML se sirve desde disco, sin arrancar WordPress.' ) . "\n";
	$svg .= sprintf( '<line x1="%d" y1="76" x2="%d" y2="76" stroke="#e2e8f0" stroke-width="1"/>', $pad, $width - $pad ) . "\n";
	$svg .= $body;
	$svg .= '</svg>' . "\n";

	return $svg;
}

/**
 * Valida un SVG como XML y corta si no parsea.
 *
 * @param string $svg   Documento.
 * @param string $label Nombre del archivo, para el mensaje.
 * @return void
 */
function we_cache_validate_xml( string $svg, string $label ): void {
	$previous = libxml_use_internal_errors( true );
	$dom      = new DOMDocument();
	$loaded   = $dom->loadXML( $svg, LIBXML_NONET );
	$errors   = libxml_get_errors();
	libxml_clear_errors();
	libxml_use_internal_errors( $previous );

	if ( ! $loaded ) {
		$messages = array();
		foreach ( $errors as $error ) {
			$messages[] = trim( $error->message ) . ' (línea ' . $error->line . ')';
		}
		we_cache_charts_fail( $label . ' no es XML válido: ' . implode( '; ', $messages ) );
	}
}

// --- Ejecución -----------------------------------------------------------

$we_cache_check = in_array( '--check', array_slice( $argv, 1 ), true );

if ( ! is_file( $we_cache_data ) ) {
	we_cache_charts_fail( 'no existe ' . $we_cache_data );
}

$we_cache_json = file_get_contents( $we_cache_data );
if ( false === $we_cache_json ) {
	we_cache_charts_fail( 'no se pudo leer ' . $we_cache_data );
}

try {
	$we_cache_doc = json_decode( $we_cache_json, true, 64, JSON_THROW_ON_ERROR );
} catch ( JsonException $exception ) {
	we_cache_charts_fail( 'el JSON no parsea: ' . $exception->getMessage() );
}

foreach ( array( 'escenarios', 'sitios', 'graficos' ) as $we_cache_key ) {
	if ( ! isset( $we_cache_doc[ $we_cache_key ] ) ) {
		we_cache_charts_fail( 'el JSON no tiene la clave "' . $we_cache_key . '".' );
	}
}

if ( ! is_dir( $we_cache_out ) && ! mkdir( $we_cache_out, 0775, true ) && ! is_dir( $we_cache_out ) ) {
	we_cache_charts_fail( 'no se pudo crear ' . $we_cache_out );
}

$we_cache_charts = array();
foreach ( $we_cache_doc['graficos'] as $we_cache_name => $we_cache_spec ) {
	$we_cache_charts[ $we_cache_name . '.svg' ] = we_cache_bar_chart( $we_cache_spec, $we_cache_doc );
}
$we_cache_charts['como-funciona.svg'] = we_cache_flow_chart( $we_cache_doc );

foreach ( $we_cache_charts as $we_cache_file => $we_cache_svg ) {
	we_cache_validate_xml( $we_cache_svg, $we_cache_file );
	$we_cache_path = $we_cache_out . '/' . $we_cache_file;

	if ( $we_cache_check ) {
		if ( ! is_file( $we_cache_path ) ) {
			we_cache_charts_fail( 'falta ' . $we_cache_file . '; corré el script sin --check.' );
		}
		if ( file_get_contents( $we_cache_path ) !== $we_cache_svg ) {
			we_cache_charts_fail( $we_cache_file . ' no coincide con el JSON; corré el script sin --check.' );
		}
		printf( "ok        %s (%d bytes)\n", $we_cache_file, strlen( $we_cache_svg ) );
		continue;
	}

	if ( false === file_put_contents( $we_cache_path, $we_cache_svg ) ) {
		we_cache_charts_fail( 'no se pudo escribir ' . $we_cache_path );
	}
	printf( "escrito   %s (%d bytes)\n", $we_cache_file, strlen( $we_cache_svg ) );
}
