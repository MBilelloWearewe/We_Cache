<?php
/**
 * Result of a server-side write: what happened, in a shape the admin notices and
 * the diagnostics can render without guessing.
 *
 * An operation has three possible endings and they are not interchangeable:
 * something was written (`written`), the same bytes were already there
 * (`unchanged`, `nothing-to-do`), or nothing was touched and the caller has to
 * tell the operator why (`*` failures).
 *
 * @package WeCache\Server
 */

declare(strict_types=1);

namespace WeCache\Server;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Outcome {

	/** A file was written. */
	public const WRITTEN = 'written';

	/** The file already had the expected contents. */
	public const UNCHANGED = 'unchanged';

	/** There was nothing to remove. */
	public const NOTHING = 'nothing-to-do';

	/** The target file does not exist and is never created on purpose. */
	public const MISSING = 'missing-file';

	/** The target file is not writable by PHP. */
	public const NOT_WRITABLE = 'not-writable';

	/** The target file cannot be read. */
	public const READ_FAILED = 'read-failed';

	/** The marked block starts and never ends: it is left alone. */
	public const MALFORMED = 'malformed-block';

	/** Replacing an existing block requires a backup directory. */
	public const NO_BACKUP_DIR = 'no-backup-dir';

	/** The previous contents could not be backed up: nothing is replaced. */
	public const BACKUP_FAILED = 'backup-failed';

	/** The atomic write failed. */
	public const WRITE_FAILED = 'write-failed';

	/** The host is not in the validated allow-list. */
	public const INVALID_HOST = 'invalid-host';

	/** The path is not a plain public page path. */
	public const INVALID_PATH = 'invalid-path';

	/** There is no body to write. */
	public const EMPTY_CONTENT = 'empty-content';

	private const MESSAGES = array(
		self::WRITTEN       => 'Se escribió el archivo.',
		self::UNCHANGED     => 'No había nada que cambiar.',
		self::NOTHING       => 'No había nada que quitar.',
		self::MISSING       => 'El archivo no existe.',
		self::NOT_WRITABLE  => 'El servidor no permite escribir ese archivo.',
		self::READ_FAILED   => 'No se pudo leer el archivo.',
		self::MALFORMED     => 'El bloque marcado está incompleto: no se tocó nada.',
		self::NO_BACKUP_DIR => 'Falta la carpeta de respaldo: no se reemplazó el bloque.',
		self::BACKUP_FAILED => 'No se pudo guardar el respaldo: no se reemplazó el bloque.',
		self::WRITE_FAILED  => 'No se pudo escribir el archivo.',
		self::INVALID_HOST  => 'El dominio no está en la lista permitida.',
		self::INVALID_PATH  => 'La ruta no es una página pública válida.',
		self::EMPTY_CONTENT => 'No hay contenido para guardar.',
	);

	private string $reason;

	private bool $changed;

	private string $file;

	private string $backup;

	/**
	 * @param string $reason  One of the reason constants.
	 * @param bool   $changed Whether the filesystem changed.
	 * @param string $file    File the outcome is about.
	 * @param string $backup  Backup file, when one was written.
	 */
	public function __construct( string $reason, bool $changed, string $file = '', string $backup = '' ) {
		$this->reason  = $reason;
		$this->changed = $changed;
		$this->file    = $file;
		$this->backup  = $backup;
	}

	/**
	 * The block (or page) was written.
	 */
	public static function written( string $file, string $backup = '' ): self {
		return new self( self::WRITTEN, true, $file, $backup );
	}

	/**
	 * The file already had exactly these contents.
	 */
	public static function unchanged( string $file ): self {
		return new self( self::UNCHANGED, false, $file );
	}

	/**
	 * Nothing had to be done: the feature is off, so nothing was written.
	 */
	public static function nothing( string $file ): self {
		return new self( self::NOTHING, false, $file );
	}

	/**
	 * The operation was refused; `reason()` says why.
	 */
	public static function failed( string $reason, string $file = '' ): self {
		return new self( $reason, false, $file );
	}

	/**
	 * Machine-readable reason of the outcome.
	 */
	public function reason(): string {
		return $this->reason;
	}

	/**
	 * Whether the filesystem changed.
	 */
	public function changed(): bool {
		return $this->changed;
	}

	/**
	 * The file the outcome is about (the written page, or the target file).
	 */
	public function file(): string {
		return $this->file;
	}

	/**
	 * Absolute path of the backup taken before the write, when there was one.
	 */
	public function backup(): string {
		return $this->backup;
	}

	/**
	 * Spanish sentence for the admin notice; the reason itself is for the code.
	 */
	public function message(): string {
		return self::MESSAGES[ $this->reason ] ?? $this->reason;
	}

	/**
	 * True when the operation ended in a state the caller asked for.
	 */
	public function ok(): bool {
		return in_array( $this->reason, array( self::WRITTEN, self::UNCHANGED, self::NOTHING ), true );
	}

	/**
	 * @return array{reason: string, changed: bool, file: string, backup: string, message: string}
	 */
	public function to_array(): array {
		return array(
			'reason'  => $this->reason,
			'changed' => $this->changed,
			'file'    => $this->file,
			'backup'  => $this->backup,
			'message' => $this->message(),
		);
	}
}
