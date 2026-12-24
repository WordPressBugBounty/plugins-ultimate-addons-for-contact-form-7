<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Private storage and token-protected delivery for generated PDFs.
 *
 * Generated PDFs used to be written to /uploads/uacf7-uploads/{form-title}.pdf,
 * a public and predictable URL that was overwritten on every submission and
 * never removed. This class keeps them under random names in a dedicated
 * directory, removes them once they are no longer needed and serves the
 * optional download link through a one-time token.
 *
 * Loaded on every request (see addons/addons.php) so that leftover files are
 * still swept and legacy files still removed when the PDF Generator addon has
 * been switched off.
 */
if ( ! class_exists( 'UACF7_PDF_Storage' ) ) {

	class UACF7_PDF_Storage {

		/** Temporary PDFs and embedded images, deleted after use. */
		const TMP_SUBDIR = 'uacf7-uploads/pdf-tmp';

		/** Non-image files linked from inside a generated PDF (kept, random names). */
		const ATTACHMENT_SUBDIR = 'uacf7-uploads/pdf-attachments';

		/** Seconds a download token (and its file) stays valid. */
		const TOKEN_TTL = 600;

		const TOKEN_PREFIX     = 'uacf7_pdf_dl_';
		const SWEEP_HOOK       = 'uacf7_pdf_tmp_sweep';
		const DOWNLOAD_ACTION  = 'uacf7_download_pdf';
		const LEGACY_OPTION    = 'uacf7_pdf_legacy_cleanup_done';

		/** @var bool */
		private static $booted = false;

		public static function init() {
			if ( self::$booted ) {
				return;
			}
			self::$booted = true;

			add_action( 'wp_ajax_' . self::DOWNLOAD_ACTION, array( __CLASS__, 'handle_download' ) );
			add_action( 'wp_ajax_nopriv_' . self::DOWNLOAD_ACTION, array( __CLASS__, 'handle_download' ) );

			add_action( self::SWEEP_HOOK, array( __CLASS__, 'sweep_tmp_dir' ) );
			add_action( 'init', array( __CLASS__, 'schedule_sweep' ) );

			add_action( 'admin_init', array( __CLASS__, 'maybe_cleanup_legacy_files' ) );
		}

		/* ---------------------------------------------------------------------
		 * Directories and file names
		 * ------------------------------------------------------------------- */

		/**
		 * Absolute path of the private temp directory, created and locked down on demand.
		 *
		 * @return string
		 */
		public static function tmp_dir() {
			$upload_dir = wp_upload_dir();
			$dir        = trailingslashit( $upload_dir['basedir'] ) . self::TMP_SUBDIR;

			if ( ! is_dir( $dir ) ) {
				wp_mkdir_p( $dir );
			}
			self::protect_tmp_dir( $dir );

			return $dir;
		}

		/**
		 * Absolute path of the directory for files linked from inside a PDF.
		 *
		 * @return string
		 */
		public static function attachment_dir() {
			$upload_dir = wp_upload_dir();
			$dir        = trailingslashit( $upload_dir['basedir'] ) . self::ATTACHMENT_SUBDIR;

			if ( ! is_dir( $dir ) ) {
				wp_mkdir_p( $dir );
			}
			if ( function_exists( 'uacf7_protect_uploads_directory' ) ) {
				uacf7_protect_uploads_directory( $dir );
			}

			return $dir;
		}

		/**
		 * Public URL of a file inside the uploads directory.
		 *
		 * @param string $path
		 * @return string
		 */
		public static function path_to_url( $path ) {
			$upload_dir = wp_upload_dir();
			$base       = wp_normalize_path( untrailingslashit( $upload_dir['basedir'] ) );
			$path       = wp_normalize_path( $path );

			if ( strpos( $path, $base . '/' ) !== 0 ) {
				return '';
			}

			return untrailingslashit( $upload_dir['baseurl'] ) . substr( $path, strlen( $base ) );
		}

		/**
		 * Unguessable random file name (32 alphanumeric characters).
		 *
		 * @return string
		 */
		public static function random_name() {
			return wp_generate_password( 32, false, false );
		}

		/**
		 * A new file path in the private temp directory: {tmp}/{random32}/{file name}.
		 *
		 * The random part is the folder, so the URL cannot be guessed while the
		 * file keeps a readable name (it is also the e-mail attachment name).
		 *
		 * @param string $file_name Desired file name, e.g. "Contact-form-1.pdf".
		 * @return string Empty string if the folder could not be created.
		 */
		public static function new_tmp_path( $file_name ) {
			return self::new_random_path( self::tmp_dir(), $file_name, 'submission.pdf' );
		}

		/**
		 * A new file path for a file linked from inside a PDF:
		 * {pdf-attachments}/{random32}/{file name}.
		 *
		 * @param string $file_name
		 * @return string Empty string if the folder could not be created.
		 */
		public static function new_attachment_path( $file_name ) {
			$path = self::new_random_path( self::attachment_dir(), $file_name, 'file' );
			if ( '' !== $path ) {
				$index_file = trailingslashit( dirname( $path ) ) . 'index.php';
				@file_put_contents( $index_file, "<?php\n// Silence is golden.\n" );
			}
			return $path;
		}

		/**
		 * @param string $base_dir
		 * @param string $file_name
		 * @param string $fallback
		 * @return string
		 */
		private static function new_random_path( $base_dir, $file_name, $fallback ) {
			$file_name = sanitize_file_name( (string) $file_name );
			if ( '' === $file_name || 'index.php' === strtolower( $file_name ) || '.htaccess' === strtolower( $file_name ) ) {
				$file_name = $fallback;
			}

			$folder = trailingslashit( $base_dir ) . self::random_name();
			if ( ! wp_mkdir_p( $folder ) ) {
				return '';
			}

			return trailingslashit( $folder ) . $file_name;
		}

		/**
		 * Deny all direct web access to the temp directory (Apache / LiteSpeed).
		 * On servers that ignore .htaccess (nginx) the random names, the missing
		 * directory listing and the short lifetime are what protect the files.
		 *
		 * @param string $dir
		 */
		private static function protect_tmp_dir( $dir ) {
			if ( ! is_dir( $dir ) ) {
				return;
			}

			$index_file = trailingslashit( $dir ) . 'index.php';
			if ( ! file_exists( $index_file ) ) {
				@file_put_contents( $index_file, "<?php\n// Silence is golden.\n" );
			}

			$htaccess_file = trailingslashit( $dir ) . '.htaccess';
			if ( ! file_exists( $htaccess_file ) ) {
				$rules = "# UACF7 private PDF storage: files are served through admin-ajax.php only\n"
					. "Options -Indexes\n"
					. "<IfModule mod_authz_core.c>\n"
					. "\tRequire all denied\n"
					. "</IfModule>\n"
					. "<IfModule !mod_authz_core.c>\n"
					. "\tOrder allow,deny\n"
					. "\tDeny from all\n"
					. "</IfModule>\n";
				@file_put_contents( $htaccess_file, $rules );
			}
		}

		/**
		 * Whether a path is a regular file at {tmp}/{random32}/{name}.
		 *
		 * @param string $path
		 * @return bool
		 */
		public static function is_tmp_file( $path ) {
			if ( ! is_string( $path ) || '' === $path || ! is_file( $path ) ) {
				return false;
			}

			$real_file = realpath( $path );
			$real_dir  = realpath( self::tmp_dir() );
			if ( false === $real_file || false === $real_dir ) {
				return false;
			}

			$real_file = wp_normalize_path( $real_file );
			$real_dir  = wp_normalize_path( $real_dir );
			$folder    = wp_normalize_path( dirname( $real_file ) );

			if ( wp_normalize_path( dirname( $folder ) ) !== $real_dir ) {
				return false;
			}

			return (bool) preg_match( '/^[A-Za-z0-9]{32}$/', basename( $folder ) );
		}

		/**
		 * Delete a temp file and its random folder. Paths outside the temp
		 * directory are ignored.
		 *
		 * @param string $path
		 */
		public static function delete_tmp_file( $path ) {
			if ( ! self::is_tmp_file( $path ) ) {
				return;
			}

			$folder = dirname( $path );
			wp_delete_file( $path );
			self::remove_folder( $folder );
		}

		/**
		 * Remove a random temp folder and anything left in it (one level, files only).
		 *
		 * @param string $folder
		 */
		private static function remove_folder( $folder ) {
			if ( ! is_dir( $folder ) || ! preg_match( '/^[A-Za-z0-9]{32}$/', basename( $folder ) ) ) {
				return;
			}

			$real_parent = realpath( dirname( $folder ) );
			$real_tmp    = realpath( self::tmp_dir() );
			if ( false === $real_parent || false === $real_tmp || wp_normalize_path( $real_parent ) !== wp_normalize_path( $real_tmp ) ) {
				return;
			}

			$entries = @scandir( $folder );
			if ( is_array( $entries ) ) {
				foreach ( $entries as $entry ) {
					$file = trailingslashit( $folder ) . $entry;
					if ( '.' !== $entry && '..' !== $entry && is_file( $file ) ) {
						wp_delete_file( $file );
					}
				}
			}
			@rmdir( $folder );
		}

		/* ---------------------------------------------------------------------
		 * One-time download links
		 * ------------------------------------------------------------------- */

		/**
		 * Register a temp file for a single download and return its link.
		 *
		 * @param string $path          File inside the temp directory.
		 * @param string $download_name File name the browser should save it as.
		 * @param string $capability    Capability required to download, '' for the submitter.
		 * @return string Download URL, '' on failure.
		 */
		public static function create_download_link( $path, $download_name, $capability = '' ) {
			if ( ! self::is_tmp_file( $path ) ) {
				return '';
			}

			$token = self::random_name();

			set_transient(
				self::TOKEN_PREFIX . $token,
				array(
					'path'       => wp_normalize_path( $path ),
					'name'       => sanitize_file_name( $download_name ),
					'capability' => (string) $capability,
				),
				self::TOKEN_TTL
			);

			return add_query_arg(
				array(
					'action' => self::DOWNLOAD_ACTION,
					'token'  => $token,
				),
				admin_url( 'admin-ajax.php' )
			);
		}

		/**
		 * Serve a registered PDF once, then delete it.
		 */
		public static function handle_download() {
			$token = isset( $_GET['token'] ) ? sanitize_text_field( wp_unslash( $_GET['token'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the random one-time token is the authorization.

			if ( ! preg_match( '/^[A-Za-z0-9]{32}$/', $token ) ) {
				wp_die( esc_html__( 'This download link is invalid or has expired.', 'ultimate-addons-for-contact-form-7' ), '', array( 'response' => 404 ) );
			}

			$key  = self::TOKEN_PREFIX . $token;
			$data = get_transient( $key );

			if ( empty( $data ) || ! is_array( $data ) || empty( $data['path'] ) ) {
				wp_die( esc_html__( 'This download link is invalid or has expired.', 'ultimate-addons-for-contact-form-7' ), '', array( 'response' => 404 ) );
			}

			if ( ! empty( $data['capability'] ) && ! current_user_can( $data['capability'] ) ) {
				wp_die( esc_html__( 'You are not allowed to download this file.', 'ultimate-addons-for-contact-form-7' ), '', array( 'response' => 403 ) );
			}

			// One-time: invalidate the token before sending anything.
			delete_transient( $key );

			$path = $data['path'];
			if ( ! self::is_tmp_file( $path ) ) {
				wp_die( esc_html__( 'This download link is invalid or has expired.', 'ultimate-addons-for-contact-form-7' ), '', array( 'response' => 404 ) );
			}

			$name = ! empty( $data['name'] ) ? $data['name'] : 'submission.pdf';
			if ( '.pdf' !== strtolower( substr( $name, -4 ) ) ) {
				$name .= '.pdf';
			}

			while ( ob_get_level() > 0 ) {
				ob_end_clean();
			}

			nocache_headers();
			header( 'Content-Type: application/pdf' );
			header( 'Content-Disposition: attachment; filename="' . str_replace( '"', '', $name ) . '"' );
			header( 'Content-Length: ' . filesize( $path ) );
			header( 'X-Content-Type-Options: nosniff' );
			header( 'X-Robots-Tag: noindex, nofollow' );

			readfile( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile

			self::delete_tmp_file( $path );
			exit;
		}

		/* ---------------------------------------------------------------------
		 * Safety net: sweep stale temp files
		 * ------------------------------------------------------------------- */

		public static function schedule_sweep() {
			if ( ! wp_next_scheduled( self::SWEEP_HOOK ) ) {
				wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', self::SWEEP_HOOK );
			}
		}

		/**
		 * Remove temp files older than twice the token lifetime (files left
		 * behind by a fatal error, an unused download link, etc.).
		 */
		public static function sweep_tmp_dir() {
			$upload_dir = wp_upload_dir();
			$dir        = trailingslashit( $upload_dir['basedir'] ) . self::TMP_SUBDIR;

			if ( ! is_dir( $dir ) ) {
				return;
			}

			$max_age = time() - ( 2 * self::TOKEN_TTL );
			$entries = @scandir( $dir );

			if ( ! is_array( $entries ) ) {
				return;
			}

			foreach ( $entries as $entry ) {
				$folder = trailingslashit( $dir ) . $entry;
				if ( is_dir( $folder ) && preg_match( '/^[A-Za-z0-9]{32}$/', $entry ) && filemtime( $folder ) < $max_age ) {
					self::remove_folder( $folder );
				}
			}
		}

		/* ---------------------------------------------------------------------
		 * One-time removal of PDFs written by older versions
		 * ------------------------------------------------------------------- */

		/**
		 * Older versions wrote {pdf-name}.pdf and {pdf-name}_db_.pdf straight
		 * into /uploads/uacf7-uploads/. Remove those exact files once.
		 *
		 * Only names that can be derived from form settings are removed: the
		 * same folder also holds user uploads stored by the Database addon,
		 * so a blanket *.pdf delete is not safe.
		 */
		public static function maybe_cleanup_legacy_files() {
			if ( get_option( self::LEGACY_OPTION ) ) {
				return;
			}
			if ( ! current_user_can( 'manage_options' ) ) {
				return;
			}

			$upload_dir = wp_upload_dir();
			$dir        = trailingslashit( $upload_dir['basedir'] ) . 'uacf7-uploads';

			if ( is_dir( $dir ) ) {
				// Stop directory listing for whatever stays in the folder.
				if ( function_exists( 'uacf7_protect_uploads_directory' ) ) {
					uacf7_protect_uploads_directory( $dir );
				}

				$names = array();

				$form_ids = get_posts(
					array(
						'post_type'      => 'wpcf7_contact_form',
						'post_status'    => 'any',
						'posts_per_page' => -1,
						'fields'         => 'ids',
						'no_found_rows'  => true,
					)
				);

				foreach ( $form_ids as $form_id ) {
					$title = get_the_title( $form_id );
					$names[] = $title;
					$names[] = sanitize_text_field( $title );

					if ( function_exists( 'uacf7_get_form_option' ) ) {
						$pdf = uacf7_get_form_option( $form_id, 'pdf_generator' );
						if ( is_array( $pdf ) && ! empty( $pdf['uacf7_pdf_name'] ) ) {
							$names[] = $pdf['uacf7_pdf_name'];
						}
					}
				}

				foreach ( array_unique( $names ) as $name ) {
					$safe = sanitize_file_name( $name );
					if ( '' === $safe ) {
						continue;
					}
					foreach ( array( $safe . '.pdf', $safe . '_db_.pdf' ) as $file_name ) {
						$path = trailingslashit( $dir ) . $file_name;
						if ( is_file( $path ) ) {
							wp_delete_file( $path );
						}
					}
				}

				// Fallback names used when the PDF name sanitized to an empty string.
				$fallbacks = glob( trailingslashit( $dir ) . 'submission-*.pdf' );
				if ( ! empty( $fallbacks ) ) {
					foreach ( $fallbacks as $path ) {
						if ( is_file( $path ) && preg_match( '/^submission-\d+(_db_)?\.pdf$/', basename( $path ) ) ) {
							wp_delete_file( $path );
						}
					}
				}
			}

			update_option( self::LEGACY_OPTION, time(), false );
		}
	}

	UACF7_PDF_Storage::init();
}
