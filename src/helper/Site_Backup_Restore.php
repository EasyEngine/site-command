<?php

namespace EE\Site\Type;

use EE;
use Symfony\Component\Filesystem\Filesystem;
use function EE\Utils\get_config_value;
use function EE\Utils\delem_log;
use function EE\Site\Utils\auto_site_name;
use function EE\Site\Utils\get_site_info;

class Site_Backup_Restore {

	// Error type constants for categorized error reporting
	const ERROR_TYPE_VALIDATION = 'validation_error';       // Invalid input
	const ERROR_TYPE_CONFIG = 'configuration_error';        // Missing config
	const ERROR_TYPE_FILESYSTEM = 'filesystem_error';       // File/dir issues
	const ERROR_TYPE_NETWORK = 'network_error';             // Upload/download
	const ERROR_TYPE_DATABASE = 'database_error';           // DB operations
	const ERROR_TYPE_DISK_SPACE = 'disk_space_error';       // Insufficient space
	const ERROR_TYPE_LOCK = 'lock_error';                   // Concurrent operation
	const ERROR_TYPE_FATAL = 'fatal_error';                 // PHP fatal
	const ERROR_TYPE_INTERRUPTED = 'interrupted';           // Killed/stopped
	const ERROR_TYPE_UNKNOWN = 'unknown_error';             // Unexpected

	// Oldest rclone EE runs: 1.64.0 added --multi-thread-chunk-size, and 1.64.1 fixed its new multi-thread and S3 code.
	const RCLONE_MIN_VERSION = '1.64.1';
	const RCLONE_INSTALLER   = 'https://rclone.org/install.sh';
	const RCLONE_INSTALL_CMD = 'curl -fsSL https://rclone.org/install.sh | sudo bash';
	// install.sh writes /usr/bin/rclone on Linux, the same file a distro package owns.
	const RCLONE_OFFICIAL_PATH = '/usr/bin/rclone';
	// Seconds for install.sh to fetch and unpack the release; a stalled download must not hang the backup.
	const RCLONE_INSTALL_TIMEOUT = 600;
	// Backups run unattended (cron, EasyEngine Dashboard): no debconf, conffile or needrestart prompt may wait for an
	// answer, and needrestart must not restart services such as Docker in the middle of one.
	const APT_GET = 'DEBIAN_FRONTEND=noninteractive NEEDRESTART_MODE=l NEEDRESTART_SUSPEND=1 apt-get'
		. ' -o Dpkg::Options::=--force-confdef -o Dpkg::Options::=--force-confold';
	// Remove, never purge: the official build must not be overwritten or shadowed by the package later.
	const RCLONE_PACKAGE_REMOVE = [
		'dpkg' => self::APT_GET . ' remove -y rclone < /dev/null',
		'rpm'  => 'dnf remove -y rclone || yum remove -y rclone',
		'snap' => 'snap remove rclone',
	];

	// 2: backups live under <rclone-path>/<site>/<host-id>/ and WP archives hold all of app/ except WP core.
	const BACKUP_FORMAT         = 2;
	const BACKUP_ID_PATTERN     = '/^\d+_\d{4}-\d{2}-\d{2}-\d{2}-\d{2}-\d{2}$/';
	const DEFAULT_NO_OF_BACKUPS = 7;
	const METADATA_SECRET_KEYS  = [ 'db_password', 'db_root_password', 'app_admin_password', 'site_auth_password' ];
	// DB names that pass both shell layers of `ee shell --command` as they are; no leading '-' (it would be an option).
	const SHELL_SAFE_DB_NAME = '/^[A-Za-z0-9_.@%+=,:][A-Za-z0-9_.@%+=,:-]*$/';

	// app/.ee-restore is the php container's scratch space during a restore; the staged files live next to app/ (get_restore_stage_dir()).
	const RESTORE_STAGE_DIR = '.ee-restore';

	// Run before db-before.sql on a rollback: the dump drops only its own tables, so tables and views a failed import created would stay.
	const DB_RESET_SQL = "SET SESSION foreign_key_checks = 0;
SET SESSION group_concat_max_len = 4294967295;
SET @ee_drop = (SELECT GROUP_CONCAT(CONCAT('`', REPLACE(TABLE_NAME, '`', '``'), '`')) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'VIEW');
SET @ee_drop = IF(@ee_drop IS NULL, 'DO 0', CONCAT('DROP VIEW IF EXISTS ', @ee_drop));
PREPARE ee_stmt FROM @ee_drop;
EXECUTE ee_stmt;
DEALLOCATE PREPARE ee_stmt;
SET @ee_drop = (SELECT GROUP_CONCAT(CONCAT('`', REPLACE(TABLE_NAME, '`', '``'), '`')) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE <> 'VIEW');
SET @ee_drop = IF(@ee_drop IS NULL, 'DO 0', CONCAT('DROP TABLE IF EXISTS ', @ee_drop));
PREPARE ee_stmt FROM @ee_drop;
EXECUTE ee_stmt;
DEALLOCATE PREPARE ee_stmt;
";

	// Root entries of a WordPress install that `wp core download` recreates.
	const WP_CORE_ENTRIES = [
		'wp-admin',
		'wp-includes',
		'index.php',
		'license.txt',
		'readme.html',
		'wp-activate.php',
		'wp-blog-header.php',
		'wp-comments-post.php',
		'wp-config-sample.php',
		'wp-cron.php',
		'wp-links-opml.php',
		'wp-load.php',
		'wp-login.php',
		'wp-mail.php',
		'wp-settings.php',
		'wp-signup.php',
		'wp-trackback.php',
		'xmlrpc.php',
	];

	// Peak of the checked core download on top of the extracted archive: package, its extraction in the container's
	// /tmp, the copy into the stage and WP-CLI's cache (WordPress 7.1: 35 MB package, 117 MB extracted).
	const WP_CORE_SIZE_ESTIMATE = 335544320;

	private $fs;
	public $site_data;
	private $rclone_config_path;

	// Properties for EasyEngine Dashboard callback handling
	private $dash_auth_enabled = false;
	private $dash_backup_id;
	private $dash_verify_token;
	private $dash_api_url;
	private $dash_backup_metadata;
	private $dash_backup_completed = false;
	private $dash_callback_sent = false; // Guard: at most one terminal callback (success XOR failure) may be emitted
	private $dash_new_backup_path; // Remote path of this run's upload, reported if the success callback fails

	// Error tracking for EasyEngine Dashboard failure callbacks
	private $dash_error_message = '';
	private $dash_error_type = 'unknown';
	private $dash_error_code = 0;

	// Global backup lock handle for serializing backups
	private $global_backup_lock_handle = null;

	private $backup_host_id = null;

	// State of the running restore (see begin_restore_transaction()); null when none is in progress.
	private $restore_txn = null;

	// metadata.json of the backup being restored.
	private $restore_metadata = [];

	// [ is_warning, message ] of drop_deprecated_session_sid_settings(), printed once the restore is committed.
	private $sid_settings_notice = null;

	private $restore_in_progress = false;

	// WordPress root the running backup excludes core from ('' = core is archived).
	private $backup_wp_root = null;

	/**
	 * @var resource|null The site directory's lock while a restore runs, so no php-compat scan reads app/ meanwhile.
	 */
	private $scan_lock;

	// stderr of the last failed `rclone lsf`.
	private $rclone_error = '';

	// DB dump of the running backup while it is in the scratch dir (backup_db()).
	private $backup_dump_file    = null;
	private $backup_dump_cleanup = false;

	// MySQL option files with the site's DB credentials (write_mysql_defaults_file()).
	private $mysql_defaults_files   = [];
	private $mysql_defaults_cleanup = false;

	// Open handles on the scratch dirs pinned by pin_scratch_dir(), kept until exit so a pinned path never means another file.
	private $scratch_handles = [];
	private $scratch_pinned  = null;

	// The restore replaced the top-level entries of app/ (htdocs included).
	private $restore_replaced_app = false;

	// The restore put the backup's custom compose files in place; the site is re-enabled after the commit.
	private $restore_custom_compose = false;

	// The per-site lock file this process created (released on any exit).
	private $site_lock_file = null;

	// Set while a shutdown handler runs: EE::error() would exit and skip the remaining handlers.
	private $in_shutdown = false;

	// ID of the site's php container while its config is restored; '' when it isn't running.
	private $php_container_id;

	public function __construct() {
		$this->fs = new Filesystem();
	}

	public function backup( $args, $assoc_args = [] ) {
		delem_log( 'site backup start' );
		$args         = auto_site_name( $args, 'site', __FUNCTION__ );
		$list_backups = \EE\Utils\get_flag_value( $assoc_args, 'list' );
		$dash_auth    = \EE\Utils\get_flag_value( $assoc_args, 'dash-auth' );

		// For --list or --dash-auth, we handle site disabled state specially
		// --list is read-only and should work regardless of site state
		// --dash-auth needs to send API callback instead of just exiting with error
		if ( $list_backups || $dash_auth ) {
			$this->site_data = get_site_info( $args, false, true, true );
		} else {
			$this->site_data = get_site_info( $args, true, true, true );
		}

		// Handle --list flag to display available backups
		if ( $list_backups ) {
			$this->check_rclone_available();
			$this->list_remote_backups();

			return; // Exit after listing backups
		}

		// Handle --dash-auth flag for EasyEngine Dashboard integration
		if ( $dash_auth ) {
			// Parse backup-id:backup-verification-token format
			$auth_parts = explode( ':', $dash_auth, 2 );
			if ( count( $auth_parts ) !== 2 || empty( $auth_parts[0] ) || empty( $auth_parts[1] ) ) {
				EE::error( 'Invalid --dash-auth format. Expected: backup-id:backup-verification-token' );
			}

			// Check for ed-api-url configuration
			$ed_api_url = get_config_value( 'ed-api-url', '' );
			if ( empty( $ed_api_url ) ) {
				EE::error( 'ed-api-url is not configured. Please set it in /opt/easyengine/config/config.yml' );
			}

			// Store dash auth info in class properties for shutdown handler
			// Must be set before any capture_error calls so API callbacks work
			$this->dash_auth_enabled = true;
			$this->dash_backup_id    = $auth_parts[0];
			$this->dash_verify_token = $auth_parts[1];
			$this->dash_api_url      = $ed_api_url;
			// The token also goes into the logged callback payloads.
			if ( method_exists( 'EE', 'obfuscate' ) ) {
				EE::obfuscate( [ $dash_auth, $this->dash_verify_token ] );
			}

			// Debug: Log parsed values
			EE::debug( 'Parsed backup_id: ' . $this->dash_backup_id );
			EE::debug( 'API URL: ' . $this->dash_api_url );

			// Register shutdown handler to send failure callback if backup doesn't complete
			register_shutdown_function( [ $this, 'dash_shutdown_handler' ] );

			// Check if site is disabled - send API callback with error
			if ( ! $this->site_data['site_enabled'] ) {
				$error_msg = sprintf( 'Site %s is disabled. Enable it with `ee site enable %s` to create backup.', $this->site_data['site_url'], $this->site_data['site_url'] );
				$this->capture_error( $error_msg, self::ERROR_TYPE_VALIDATION, 1003 );
				EE::error( $error_msg );
			}
		}

		// Fails on an invalid backup-host-id before any lock is taken.
		$this->get_backup_host_id();

		$this->run_guarded( 'create_backup' );

		delem_log( 'site backup end' );
	}

	/**
	 * Everything of `ee site backup` after the argument checks.
	 */
	private function create_backup() {
		// Acquire global lock to serialize backups (prevents OOM from concurrent backups)
		$this->acquire_global_backup_lock();

		// Register shutdown handler to release lock on any exit (error, crash, etc.)
		register_shutdown_function( [ $this, 'release_global_backup_lock' ] );

		$this->pre_backup_check();
		$this->ensure_no_interrupted_restore();
		$backup_dir = EE_BACKUP_DIR . '/' . $this->site_data['site_url'];

		$this->fs->remove( $backup_dir );
		$this->fs->mkdir( $backup_dir );

		$this->dash_backup_metadata = $this->backup_site_details( $backup_dir );

		switch ( $this->site_data['site_type'] ) {
			case 'html':
				$this->backup_html( $backup_dir );
				break;
			case 'php':
			case 'wp':
				$this->backup_php_wp( $backup_dir );
				break;
			default:
				$this->capture_error(
					sprintf( 'Backup is not supported for site type: %s', $this->site_data['site_type'] ),
					self::ERROR_TYPE_VALIDATION,
					1002
				);
				EE::error( 'Backup is not supported for this site type.' );
		}

		$this->rclone_upload( $backup_dir );
		$this->fs->remove( $backup_dir );

		$this->release_site_lock();

		// The callback retries for up to 15 minutes: other sites' backups must not wait for it (BKP-11).
		$this->release_global_backup_lock();

		if ( $this->dash_auth_enabled ) {
			$api_success = $this->send_dash_success_callback(
				$this->dash_api_url,
				$this->dash_backup_id,
				$this->dash_verify_token,
				$this->dash_backup_metadata
			);

			if ( $api_success ) {
				// Backup is now registered with the EasyEngine Dashboard; only then is it safe to
				// mark complete (suppressing the shutdown failure callback) and prune.
				$this->dash_backup_completed = true;
				$this->cleanup_old_backups();
			} else {
				// Never delete an uploaded backup because only the callback failed. dash_backup_completed stays
				// false, so the shutdown handler sends the single failure callback with this message.
				$message = sprintf(
					'Backup uploaded to %s but the EasyEngine Dashboard success callback failed; the backup was kept.',
					$this->dash_new_backup_path
				);
				$this->capture_error( $message, self::ERROR_TYPE_NETWORK, 4004 );
				EE::error( $message );
			}
		} else {
			// Non-dash path: backup is done once the upload succeeds.
			$this->dash_backup_completed = true;
		}

		EE::success( 'Backup created successfully.' );
	}

	/**
	 * Shutdown handler to send failure callback to EasyEngine Dashboard if backup didn't complete.
	 * This is called when script terminates (including via EE::error which calls exit).
	 *
	 * Automatically captures fatal errors and interrupted processes if no error was
	 * explicitly captured during backup execution.
	 */
	public function dash_shutdown_handler() {
		// Only send a failure callback if dash auth was enabled, the backup didn't
		// complete, and no terminal callback (success or failure) has been sent yet.
		if ( $this->dash_auth_enabled && ! $this->dash_backup_completed && ! $this->dash_callback_sent ) {

			// If no error was captured yet, try to capture shutdown error
			if ( empty( $this->dash_error_message ) ) {
				$last_error = error_get_last();

				// Check if this was a fatal PHP error
				if ( $last_error && in_array( $last_error['type'], [
						E_ERROR,
						E_PARSE,
						E_CORE_ERROR,
						E_COMPILE_ERROR,
						E_USER_ERROR
					] ) ) {
					$this->capture_error(
						sprintf(
							'PHP Fatal Error: %s in %s:%d',
							$last_error['message'],
							basename( $last_error['file'] ),
							$last_error['line']
						),
						self::ERROR_TYPE_FATAL,
						5001
					);
				} else {
					// Script was killed, interrupted, or failed unexpectedly
					$this->capture_error(
						'Backup process was interrupted or killed unexpectedly',
						self::ERROR_TYPE_INTERRUPTED,
						6000
					);
				}
			}

			// The later shutdown handlers would only run after the callback's retries (up to 15 minutes): clean up and
			// release the locks first, so other backups don't wait for the EasyEngine Dashboard (BKP-11).
			$this->remove_backup_dump();
			$this->remove_mysql_defaults_files();
			$this->release_site_lock();
			$this->release_global_backup_lock();

			$this->send_dash_failure_callback(
				$this->dash_api_url,
				$this->dash_backup_id,
				$this->dash_verify_token
			);
		}
	}

	/**
	 * Capture error details for EasyEngine Dashboard failure callback.
	 * Stores error information to be sent when backup fails.
	 *
	 * @param string $message Error message describing what went wrong.
	 * @param string $type    Error type category (use ERROR_TYPE_* constants).
	 * @param int $code       Error code for additional context (optional).
	 */
	private function capture_error( $message, $type = self::ERROR_TYPE_UNKNOWN, $code = 0 ) {
		// Only capture the first error (root cause)
		if ( empty( $this->dash_error_message ) ) {
			$this->dash_error_message = $message;
			$this->dash_error_type    = $type;
			$this->dash_error_code    = $code;

			EE::debug( sprintf(
				'Captured error for EasyEngine Dashboard: [%s] %s (code: %d)',
				$type,
				$message,
				$code
			) );
		}
	}

	public function restore( $args, $assoc_args = [] ) {

		delem_log( 'site restore start' );
		$args            = auto_site_name( $args, 'site', __FUNCTION__ );
		$this->site_data = get_site_info( $args, true, true, true );

		$backup_id  = \EE\Utils\get_flag_value( $assoc_args, 'id' );
		$backup_dir = EE_BACKUP_DIR . '/' . $this->site_data['site_url'];

		// Fails on an invalid backup-host-id before any lock is taken.
		$this->get_backup_host_id();

		if ( $backup_id ) {

			// resolve_restore_path() lists remote backups (rclone lsf) before the
			// pre_restore_check() preflight below, so check rclone here too --
			// otherwise a missing rclone surfaces as a misleading "Invalid backup
			// ID" instead of the friendly "rclone is not installed" message.
			$this->check_rclone_available();

			$this->rclone_config_path = $this->resolve_restore_path( $backup_id );
		}

		// Before the download dir: a restore refused here leaves nothing behind.
		$this->hold_scan_lock();

		// Only once the id is valid: a refused --id left an empty download dir behind (BKP-22).
		if ( ! $this->fs->exists( $backup_dir ) ) {
			$this->fs->mkdir( $backup_dir );
		}

		// Registered before the site lock's release handler so a rollback runs while the lock is still held.
		register_shutdown_function( [ $this, 'rollback_restore_on_shutdown' ] );

		$this->run_guarded( 'run_restore', $backup_dir );

		delem_log( 'site restore end' );
	}

	/**
	 * Everything of `ee site restore` from the pre-checks on.
	 *
	 * @param string $backup_dir Local download dir.
	 */
	private function run_restore( $backup_dir ) {
		$this->pre_restore_check();

		if ( 'wp' === $this->site_data['site_type'] ) {
			$this->restore_wp( $backup_dir );
		} else {
			$this->restore_site( $backup_dir );
		}

		// Once per restore (BKP-13), after the commit like the restart below: it recreates the containers.
		if ( $this->restore_custom_compose ) {
			EE::log( 'Custom docker-compose file(s) updated.' );
			EE::run_command( [ 'site', 'enable', $this->site_data['site_url'] ], [ 'force' => true ] );
		}

		$this->clear_download_dir();
		$this->restore_in_progress = false;

		if ( $this->restore_replaced_app ) {
			// Mounts inside the containers below /var/www/htdocs (admin-tools' ee-admin, custom compose volumes) stay on the old
			// directory until the containers start again.
			EE::log( 'Restarting the site containers.' );
			EE::run_command( [ 'site', 'restart', $this->site_data['site_url'] ], [], [] );
		} else {
			EE::log( 'Reloading site.' );
			EE::run_command( [ 'site', 'reload', $this->site_data['site_url'] ], [], [] );
		}

		$this->release_site_lock();

		EE::success( 'Site restored successfully.' );
	}

	/**
	 * Run a method and turn an uncaught exception into EE::error(): left uncaught, it ends in the site command's
	 * fatal-error handler, which exits before the restore rollback and the lock release handlers run.
	 *
	 * @param string $method Method name.
	 * @param mixed  ...$args Arguments.
	 */
	private function run_guarded( $method, ...$args ) {
		try {
			$this->$method( ...$args );
		} catch ( \Throwable $e ) {
			if ( $e instanceof \EE\ExitException ) {
				throw $e;
			}
			$this->capture_error( 'Unexpected error: ' . $e->getMessage(), self::ERROR_TYPE_FATAL, 5004 );
			EE::error( 'Unexpected error: ' . $e->getMessage() );
		}
	}

	private function run_wp_cli_command( $command, $skip_plugins_themes = false ) {
		$shell_command = 'timeout -k 10 --preserve-status 120 wp ';
		if ( $skip_plugins_themes ) {
			$shell_command .= ' --skip-plugins --skip-themes ';
		}
		$shell_command .= $command;
		$output        = $this->launch_ee_shell( $shell_command );
		$clean_output  = trim( $output->stdout );

		return empty( $clean_output ) ? '-' : $clean_output;
	}

	/**
	 * Run $command through `ee shell` from EE_ROOT_DIR: a child ee reads ee.yml upward from its cwd, which must never be the site's.
	 *
	 * @param string $command Command for the site's shell.
	 *
	 * @return \EE\ProcessRun
	 */
	private function launch_ee_shell( $command ) {
		return EE::launch( $this->get_ee_shell_command( $command ), false, true, [], null, EE_ROOT_DIR );
	}

	/**
	 * Build a child `ee shell` command that runs the current EE binary, not whatever `ee` is on PATH.
	 *
	 * @param string $command Command to run inside the site's php container.
	 *
	 * @return string
	 */
	private function get_ee_shell_command( $command ) {
		$ee_script = class_exists( 'Phar' ) ? \Phar::running( false ) : '';
		if ( '' === $ee_script ) {
			$ee_script = EE_ROOT . '/php/boot-fs.php';
		}

		return sprintf(
			'%s %s shell %s --skip-tty --command=%s',
			escapeshellarg( \EE\Utils\get_php_binary() ),
			escapeshellarg( $ee_script ),
			escapeshellarg( $this->site_data['site_url'] ),
			escapeshellarg( $command )
		);
	}

	private function backup_site_details( $backup_dir ) {

		$backup_data = [];
		if ( 'wp' === $this->site_data['site_type'] ) {

			$post_count    = $this->run_wp_cli_command( 'post list --format=count', true );
			$page_count    = $this->run_wp_cli_command( 'post list --post_type=page --format=count', true );
			$comment_count = $this->run_wp_cli_command( 'comment list --format=count', true );
			$table_prefix  = $this->run_wp_cli_command( 'config get table_prefix', true );

			$query      = 'SELECT COUNT(*) FROM ' . $table_prefix . 'posts WHERE post_type = "attachment"';
			$query_file = EE_ROOT_DIR . '/sites/' . $this->site_data['site_url'] . '/app/htdocs/query.sql';
			$this->fs->dumpFile( $query_file, $query );
			$upload_count = $this->run_wp_cli_command( 'db query < /var/www/htdocs/query.sql --skip-column-names | tr -d \'[:space:]\'', true );
			$upload_count = empty( $upload_count ) ? 0 : $upload_count;
			$this->fs->remove( $query_file );

			$plugin_count = $this->run_wp_cli_command( 'plugin list --format=count' );
			// if it is not a number, then make it -
			$plugin_count = is_numeric( $plugin_count ) ? $plugin_count : '-';
			$theme_count  = $this->run_wp_cli_command( 'theme list --format=count' );
			// if it is not a number, then make it -
			$theme_count = is_numeric( $theme_count ) ? $theme_count : '-';
			$user_count  = $this->run_wp_cli_command( 'user list --format=count', true );
			$wp_version  = $this->run_wp_cli_command( 'core version', true );

			$backup_data = array(
				'site_url'      => $this->site_data['site_url'],
				'site_type'     => $this->site_data['site_type'],
				'post_count'    => $post_count,
				'page_count'    => $page_count,
				'comment_count' => $comment_count,
				'upload_count'  => $upload_count,
				'plugin_count'  => $plugin_count,
				'theme_count'   => $theme_count,
				'user_count'    => $user_count,
				'wp_version'    => $wp_version,
			);

			$plugin_list    = "plugin list --format=json";
			$plugins_output = $this->run_wp_cli_command( $plugin_list );
			$plugins        = [];
			if ( '-' !== $plugins_output && ! empty( $plugins_output ) ) {

				// Check if the output is a valid JSON
				if ( ! json_decode( $plugins_output ) ) {
					EE::warning( 'Failed to get plugin list.' );
				} else {
					$plugins = json_decode( $plugins_output, true );
					$plugins = array_map(
						function ( $plugin ) {
							return [
								'name'    => $plugin['name'],
								'status'  => $plugin['status'],
								'version' => $plugin['version'],
							];
						}, $plugins
					);
				}
			}

			$theme_list    = "theme list --format=json";
			$themes_output = $this->run_wp_cli_command( $theme_list );
			$themes        = [];
			if ( '-' !== $themes_output && ! empty( $themes_output ) ) {

				// Check if the output is a valid JSON
				if ( ! json_decode( $themes_output ) ) {
					EE::warning( 'Failed to get theme list.' );
				} else {
					$themes = json_decode( $themes_output, true );
					$themes = array_map(
						function ( $theme ) {
							return [
								'name'    => $theme['name'],
								'status'  => $theme['status'],
								'version' => $theme['version'],
							];
						}, $themes
					);
				}
			}


			$meta_data = [
				'siteUrl'          => $this->site_data['site_url'],
				'phpVersion'       => $this->site_data['php_version'],
				'wordpressVersion' => $wp_version,
				'plugins'          => [ $plugins ],
				'themes'           => [ $themes ],
			];

			$meta_file = $backup_dir . '/meta.json';
			$this->fs->dumpFile( $meta_file, json_encode( $meta_data, JSON_PRETTY_PRINT ) );
		} else {
			$backup_data = [
				'site_url'  => $this->site_data['site_url'],
				'site_type' => $this->site_data['site_type'],
			];
		}

		$remote_path                = $this->get_remote_path();
		$backup_data['remote_path'] = explode( ':', $remote_path )[1];

		$backup_data['backup_format']   = self::BACKUP_FORMAT;
		$backup_data['backup_host_id']  = $this->get_backup_host_id();
		$backup_data['backup_hostname'] = (string) gethostname();
		if ( 'wp' === $this->site_data['site_type'] ) {
			// Where restore puts WordPress core back; '' = core is in the archive.
			$this->backup_wp_root = (string) $this->get_wp_root_rel();
			// Only releases can be downloaded again (6.8.1, 6.7-RC1, 6.7-beta1); nightlies like 6.9-alpha-60123 can't.
			if ( '' !== $this->backup_wp_root && ! preg_match( '/^\d+\.\d+(\.\d+)?(-(beta|RC)\d+)?$/', (string) $backup_data['wp_version'] ) ) {
				if ( preg_match( '/^\d+\.\d+/', (string) $backup_data['wp_version'] ) ) {
					EE::warning( sprintf( 'WordPress %s can\'t be downloaded again at restore time, so WordPress core is included in the backup.', $backup_data['wp_version'] ) );
				} else {
					EE::warning( 'Could not read the WordPress version, so WordPress core is included in the backup.' );
				}
				$this->backup_wp_root = '';
			}
			$backup_data['wp_root'] = $this->backup_wp_root;
		}

		$backup_data = array_merge( $this->site_data, $backup_data );
		// Credentials stay out of the backup: restore uses the current site's, and the metadata is also kept unencrypted on the remote and in EE_BACKUP_DIR.
		foreach ( self::METADATA_SECRET_KEYS as $key ) {
			unset( $backup_data[ $key ] );
		}

		$backup_data_file = $backup_dir . '/metadata.json';
		$metadata_copy    = EE_BACKUP_DIR . '/' . $this->site_data['site_url'] . '.metadata.json';

		$this->fs->dumpFile( $backup_data_file, json_encode( $backup_data, JSON_PRETTY_PRINT ) );
		$this->fs->copy( $backup_data_file, $metadata_copy );

		return $backup_data;
	}


	private function maybe_backup_custom_docker_compose( $backup_dir ) {

		$custom_docker_compose = EE_ROOT_DIR . '/sites/' . $this->site_data['site_url'] . '/docker-compose-custom.yml';
		if ( $this->fs->exists( $custom_docker_compose ) ) {
			$this->fs->copy( $custom_docker_compose, $backup_dir . '/docker-compose-custom.yml' );
		}

		$custom_docker_compose_dir = EE_ROOT_DIR . '/sites/' . $this->site_data['site_url'] . '/user-docker-compose';

		if ( $this->fs->exists( $custom_docker_compose_dir ) ) {
			$custom_docker_compose_dir_archive = $backup_dir . '/user-docker-compose.zip';
			$archive_command                   = sprintf( 'cd %s && 7z a -mx=1 %s .', $custom_docker_compose_dir, $custom_docker_compose_dir_archive );
			$result                            = EE::launch( $archive_command );

			// 7z exit codes: 0=success, 1=warning (non-fatal), 2+=fatal error
			// This is optional, so we just log a warning instead of failing
			if ( $result->return_code >= 2 ) {
				EE::warning( 'Failed to backup custom docker-compose directory. Continuing with backup.' );
				$this->fs->remove( $custom_docker_compose_dir_archive );
			} elseif ( EE::launch( sprintf( '7z t %s', escapeshellarg( $custom_docker_compose_dir_archive ) ) )->return_code >= 2 ) {
				// Optional archive: warn (and drop the corrupt zip) instead of aborting the whole backup.
				EE::warning( 'Custom docker-compose archive failed integrity check. Excluding it from the backup.' );
				$this->fs->remove( $custom_docker_compose_dir_archive );
			}
		}
	}

	private function backup_site_dir( $backup_dir, $exclude = [] ) {

		EE::log( 'Backing up site files.' );
		EE::log( 'This may take some time.' );
		$site_dir    = $this->get_site_app_dir();
		$backup_file = $backup_dir . '/' . $this->site_data['site_url'] . '.zip';

		// -snl on every build: 7-Zip 23+ follows symlinks by default (a link to / would pull host files into the backup),
		// p7zip 16.02 and Debian's 26.02 store them as links. Link targets inside app/ are archived at their real path (BKP-10).
		$exclude[] = self::RESTORE_STAGE_DIR;
		// app/ is www-data's home in the php container: its tool caches (WP-CLI keeps every downloaded package) are no site data.
		$exclude = array_merge( $exclude, [ '.wp-cli/cache', '.composer/cache', '.cache' ] );
		if ( ! empty( $this->site_data['db_name'] ) ) {
			// Added before the files: a site file at this path must not replace the fresh dump.
			$exclude[] = 'sql/' . $this->site_data['site_url'] . '.sql';
		}
		$backup_command = sprintf( 'cd %s && 7z a -snl -mx=1 %s . %s', escapeshellarg( $site_dir ), escapeshellarg( $backup_file ), $this->get_7z_exclude_switches( $exclude ) );

		$result = EE::launch( $backup_command );

		// 7z exit codes: 0=success, 1=warning (non-fatal), 2+=fatal error
		// Exit code 1 means warnings (e.g., missing symlink targets) but archive is still created
		if ( $result->return_code >= 2 || ! $this->fs->exists( $backup_file ) ) {
			$this->capture_error(
				'Failed to create site backup archive',
				self::ERROR_TYPE_FILESYSTEM,
				3002
			);
			EE::error( 'Failed to create backup archive. Please check disk space and file permissions.' );
		}

		$this->verify_archive_integrity( $backup_file );

		return $backup_file;
	}

	/**
	 * Run `7z t` on a freshly-created backup archive and abort if it is corrupt.
	 *
	 * Catches silently-truncated/corrupt archives before they are uploaded, so a
	 * broken backup never replaces a good one in remote storage.
	 *
	 * @param string $archive Absolute path to the archive to test.
	 */
	private function verify_archive_integrity( $archive ) {
		// 7z exit codes: 0=success, 1=warning (non-fatal), 2+=fatal error.
		if ( EE::launch( sprintf( '7z t %s', escapeshellarg( $archive ) ) )->return_code < 2 ) {
			return;
		}

		$this->capture_error(
			sprintf( 'Backup archive failed integrity check: %s', $archive ),
			self::ERROR_TYPE_FILESYSTEM,
			3005
		);
		EE::error( 'Backup archive failed integrity verification. Aborting before upload to avoid overwriting a good backup.' );
	}

	/**
	 * `-x!` switches for paths relative to the archived directory (anchored there by 7z on all supported builds).
	 *
	 * @param string[] $paths Relative paths.
	 *
	 * @return string
	 */
	private function get_7z_exclude_switches( $paths ) {
		return implode(
			' ',
			array_map(
				function ( $path ) {
					return escapeshellarg( '-x!' . $path );
				},
				array_unique( $paths )
			)
		);
	}

	/**
	 * WordPress root relative to app/ ('htdocs', 'htdocs/current', ...), or null when it has no wp-content.
	 *
	 * @param bool $real Resolve symlinks (e.g. current -> releases/<n>): 7z archives the files at their real path.
	 *
	 * @return string|null
	 */
	private function get_wp_root_rel( $real = true ) {
		$rel     = trim( str_replace( '/var/www/', '', $this->site_data['site_container_fs_path'] ), '/' );
		$app_dir = $this->get_site_app_dir();

		foreach ( \EE\Site\Utils\get_wp_root_candidates( $rel ) as $candidate ) {
			if ( ! $this->fs->exists( $app_dir . '/' . $candidate . '/wp-content' ) ) {
				continue;
			}

			$root_real = realpath( $app_dir . '/' . $candidate );
			$app_real  = realpath( $app_dir );
			if ( $real && false !== $root_real && false !== $app_real && 0 === strpos( $root_real, $app_real . '/' ) ) {
				return substr( $root_real, strlen( $app_real ) + 1 );
			}

			return $candidate;
		}

		return null;
	}

	private function get_site_app_dir() {
		return EE_ROOT_DIR . '/sites/' . $this->site_data['site_url'] . '/app';
	}

	private function backup_wp_content_dir( $backup_dir ) {
		$wp_root = $this->get_wp_root_rel();

		if ( null === $wp_root ) {
			EE::warning( 'wp-content directory not found in the site.' );
			EE::log( 'Backing up complete site directory.' );

			return $this->backup_site_dir( $backup_dir ); // Backup all if wp-content not found
		}
		if ( '' === $this->backup_wp_root ) {
			return $this->backup_site_dir( $backup_dir );
		}

		$public_dir = $this->get_site_app_dir() . '/' . trim( str_replace( '/var/www/', '', $this->site_data['site_container_fs_path'] ), '/' );
		if ( $public_dir !== $this->get_site_app_dir() . '/' . $this->get_wp_root_rel( false ) && ! $this->fs->exists( $public_dir . '/wp-cli.yml' ) ) {
			$this->fs->dumpFile( $public_dir . '/wp-cli.yml', 'path: current/' );
		}

		// Everything in app/ except WordPress core, which restore downloads again for meta.json's version (BKP-9).
		// meta.json itself stays next to the archive, so it can't clash with a site file of that name.
		$exclude = [];
		foreach ( self::WP_CORE_ENTRIES as $entry ) {
			$exclude[] = $wp_root . '/' . $entry;
		}
		// Temp files this backup writes into the webroot.
		foreach ( [ 'query.sql', 'db_size_query.sql', $this->site_data['site_url'] . '.sql' ] as $temp_file ) {
			$exclude[] = 'htdocs/' . $temp_file;
		}

		// Symlinks are archived as links, so a target outside app/ is not in the backup.
		$uploads = $this->get_site_app_dir() . '/' . $wp_root . '/wp-content/uploads';
		if ( is_link( $uploads ) ) {
			$target = realpath( $uploads );
			if ( false === $target || 0 !== strpos( $target, realpath( $this->get_site_app_dir() ) . '/' ) ) {
				EE::warning( sprintf( 'wp-content/uploads links to %s, outside the site directory: only the link is backed up, not the uploaded files.', readlink( $uploads ) ) );
			}
		}

		return $this->backup_site_dir( $backup_dir, $exclude );
	}

	private function backup_nginx_conf( $backup_dir ) {
		EE::log( 'Backing up nginx configuration.' );

		$conf_dir       = EE_ROOT_DIR . '/sites/' . $this->site_data['site_url'] . '/config';
		$backup_file    = $backup_dir . '/conf.zip';
		$backup_command = sprintf( 'cd %s && 7z a -mx=1 %s nginx', $conf_dir, $backup_file );

		$result = EE::launch( $backup_command );

		// 7z exit codes: 0=success, 1=warning (non-fatal), 2+=fatal error
		if ( $result->return_code >= 2 || ! $this->fs->exists( $backup_file ) ) {
			$this->capture_error(
				'Failed to create nginx configuration backup archive',
				self::ERROR_TYPE_FILESYSTEM,
				3002
			);
			EE::error( 'Failed to create nginx configuration backup archive. Please check disk space and file permissions.' );
		}

		$this->verify_archive_integrity( $backup_file );
	}

	private function backup_php_conf( $backup_dir ) {
		EE::log( 'Backing up php configuration.' );

		$conf_dir       = EE_ROOT_DIR . '/sites/' . $this->site_data['site_url'] . '/config';
		$backup_file    = $backup_dir . '/conf.zip';
		$backup_command = sprintf( 'cd %s && 7z u -mx=1 %s php', $conf_dir, $backup_file );

		$result = EE::launch( $backup_command );

		// 7z exit codes: 0=success, 1=warning (non-fatal), 2+=fatal error
		if ( $result->return_code >= 2 || ! $this->fs->exists( $backup_file ) ) {
			$this->capture_error(
				'Failed to create PHP configuration backup archive',
				self::ERROR_TYPE_FILESYSTEM,
				3002
			);
			EE::error( 'Failed to create PHP configuration backup archive. Please check disk space and file permissions.' );
		}

		$this->verify_archive_integrity( $backup_file );
	}

	private function backup_html( $backup_dir ) {
		$this->backup_site_dir( $backup_dir );
		$this->maybe_backup_custom_docker_compose( $backup_dir );
		$this->backup_nginx_conf( $backup_dir );
	}


	private function backup_php_wp( $backup_dir ) {
		$this->maybe_backup_custom_docker_compose( $backup_dir );
		$this->backup_nginx_conf( $backup_dir );
		$this->backup_php_conf( $backup_dir );

		if ( ! empty( $this->site_data['db_name'] ) ) {
			$this->backup_db( $backup_dir );
		}

		if ( 'wp' === $this->site_data['site_type'] ) {
			$this->backup_wp_content_dir( $backup_dir );
		} else {
			$this->backup_site_dir( $backup_dir );
		}
	}

	private function backup_db( $backup_dir ) {
		// Flush MySQL privileges before backup
		if ( 'running' === \EE_DOCKER::container_status( GLOBAL_DB_CONTAINER ) ) {
			EE::exec( 'docker exec -it ' . GLOBAL_DB_CONTAINER . " bash -c 'mysql --skip-ssl -uroot -p\$MYSQL_ROOT_PASSWORD -e\"FLUSH PRIVILEGES\"'" );
		}

		EE::log( 'Backing up database.' );
		$db_name      = $this->site_data['db_name'];
		$db_user      = $this->site_data['db_user'];
		$db_password  = $this->site_data['db_password'];
		$db_host      = $this->site_data['db_host'];
		$backup_file  = $backup_dir . '/' . $this->site_data['site_url'] . '.zip';
		$sql_filename = $this->site_data['site_url'] . '.sql';
		$sql_file     = $backup_dir . '/sql/' . $sql_filename;

		$this->fs->mkdir( $backup_dir . '/sql' );

		// Dumped into the scratch dir next to the webroot, never into htdocs/, and removed on any failure or exit (BKP-2).
		$dump = $this->prepare_scratch_dir() . '/' . $sql_filename;
		if ( $this->path_exists( $dump ) ) {
			unlink( $dump );
		}
		$this->backup_dump_file = $dump;
		if ( ! $this->backup_dump_cleanup ) {
			register_shutdown_function( [ $this, 'remove_backup_dump' ] );
			$this->backup_dump_cleanup = true;
		}

		$backup_command = sprintf( 'mysqldump --defaults-extra-file=%s --skip-ssl --single-transaction %s > /var/www/%s/%s', $this->write_mysql_defaults_file(), $this->get_shell_safe_db_name(), self::RESTORE_STAGE_DIR, $sql_filename );
		// Checked: the redirect creates the file even when mysqldump fails (e.g. it can't read the option file).
		$result = $this->launch_ee_shell( $backup_command );
		$this->remove_mysql_defaults_files();

		clearstatcache();
		if ( $result->return_code || is_link( $dump ) || ! is_file( $dump ) || 0 === filesize( $dump ) ) {
			$this->remove_backup_dump();
			$this->capture_error(
				sprintf( 'Database backup failed for database: %s', $db_name ),
				self::ERROR_TYPE_DATABASE,
				4002
			);
			EE::error( 'Database backup failed. Please check database credentials and connectivity. ' . trim( $result->stderr ) );
		}

		// mv, not rename(): across filesystems rename() copies a symlink's target, mv moves the link itself.
		$this->assert_scratch_dir();
		$moved = EE::exec( sprintf( 'mv -f %s %s', escapeshellarg( $dump ), escapeshellarg( $sql_file ) ) );
		clearstatcache();
		// The site's code can swap the dump for a symlink until it is moved; 7z would archive the link's host target as root.
		if ( ! $moved || is_link( $sql_file ) || ! is_file( $sql_file ) ) {
			$this->fs->remove( $sql_file );
			$this->capture_error( 'Failed to move the database dump into the backup', self::ERROR_TYPE_DATABASE, 4005 );
			EE::error( 'Database backup failed: the dump could not be moved into the backup, or it was replaced (e.g. by a symlink).' );
		}
		$this->backup_dump_file = null;
		$this->remove_backup_dump();

		$backup_command = sprintf( 'cd %s && 7z u -snl -mx=1 %s sql', $backup_dir, $backup_file );

		$result = EE::launch( $backup_command );

		// 7z exit codes: 0=success, 1=warning (non-fatal), 2+=fatal error
		if ( $result->return_code >= 2 || ! $this->fs->exists( $backup_file ) ) {
			$this->capture_error(
				'Failed to compress database backup into archive',
				self::ERROR_TYPE_FILESYSTEM,
				3002
			);
			EE::error( 'Failed to compress database backup. Please check disk space.' );
		}

		$this->fs->remove( $backup_dir . '/sql' );
	}

	/**
	 * Put the backup's custom compose files in place as the last step before the commit (every docker-compose call of
	 * the site, `ee shell` too, reads them); a rollback puts back the saved ones.
	 *
	 * @param string $backup_dir Local directory holding the downloaded backup.
	 */
	private function restore_custom_docker_compose( $backup_dir ) {
		$site_dir = EE_ROOT_DIR . '/sites/' . $this->site_data['site_url'];
		$file     = $backup_dir . '/docker-compose-custom.yml';
		$archive  = $backup_dir . '/user-docker-compose.zip';

		if ( ! $this->fs->exists( $file ) && ! $this->fs->exists( $archive ) ) {
			return;
		}

		$this->snapshot_custom_compose( $site_dir );

		if ( $this->fs->exists( $file ) ) {
			$this->fs->copy( $file, $site_dir . '/docker-compose-custom.yml', true );
		}
		if ( $this->fs->exists( $archive ) ) {
			$this->fs->mkdir( $site_dir . '/user-docker-compose' );
			$this->exec_or_fail( sprintf( 'unzip -o %s -d %s < /dev/null', escapeshellarg( $archive ), escapeshellarg( $site_dir . '/user-docker-compose' ) ), 'Failed to restore the custom docker-compose files.' );
		}

		// The `site enable` after the commit would fail on files docker-compose rejects, with nothing left to roll back.
		$cwd = getcwd();
		chdir( $site_dir );
		$command = \EE_DOCKER::docker_compose_with_custom() . ' config -q';
		if ( false !== $cwd ) {
			chdir( $cwd );
		}
		$test = EE::launch( $command, false, true, [], null, $site_dir );
		if ( $test->return_code ) {
			EE::error( 'The custom docker-compose files in the backup fail `docker-compose config`: ' . trim( $test->stderr ) );
		}

		$this->restore_custom_compose = true;
	}

	/**
	 * Copy the site's custom compose files so a rollback can put them back; what is missing stays missing in the copy.
	 *
	 * @param string $site_dir Site dir.
	 */
	private function snapshot_custom_compose( $site_dir ) {
		$saved = $this->get_compose_snapshot_dir();
		$this->fs->remove( $saved );
		$this->fs->mkdir( $saved, 0700 );

		if ( $this->fs->exists( $site_dir . '/docker-compose-custom.yml' ) ) {
			$this->fs->copy( $site_dir . '/docker-compose-custom.yml', $saved . '/docker-compose-custom.yml', true );
		}
		if ( is_dir( $site_dir . '/user-docker-compose' ) ) {
			$this->exec_or_fail( sprintf( 'rsync -a %s/ %s/', escapeshellarg( $site_dir . '/user-docker-compose' ), escapeshellarg( $saved . '/user-docker-compose' ) ), 'Could not save the current custom docker-compose files.' );
		}

		$this->restore_txn['compose'] = true;
		$this->write_restore_journal();
	}

	/**
	 * Not in the stage: its fallback inside app/ is reachable by the site, and a compose file it planted there would run
	 * with host mounts.
	 *
	 * @return string
	 */
	private function get_compose_snapshot_dir() {
		return EE_BACKUP_DIR . '/' . $this->site_data['site_url'] . '.compose-before';
	}

	/**
	 * @return bool
	 */
	private function rollback_custom_compose() {
		$site_dir = EE_ROOT_DIR . '/sites/' . $this->site_data['site_url'];
		$saved    = $this->get_compose_snapshot_dir();

		// Without the copy, a missing file in it would read as "did not exist" and the live one would be removed.
		if ( ! is_dir( $saved ) ) {
			EE::warning( 'Could not put back the custom docker-compose files: their saved copy is missing.' );

			return false;
		}

		try {
			if ( is_file( $saved . '/docker-compose-custom.yml' ) ) {
				$this->fs->copy( $saved . '/docker-compose-custom.yml', $site_dir . '/docker-compose-custom.yml', true );
			} else {
				$this->fs->remove( $site_dir . '/docker-compose-custom.yml' );
			}
			if ( is_dir( $saved . '/user-docker-compose' ) ) {
				// --ignore-times: a restored file with the size and mtime of the saved one would otherwise be skipped.
				if ( ! EE::exec( sprintf( 'rsync -a --ignore-times --delete %s/ %s/', escapeshellarg( $saved . '/user-docker-compose' ), escapeshellarg( $site_dir . '/user-docker-compose' ) ) ) ) {
					throw new \RuntimeException( 'rsync failed' );
				}
			} else {
				$this->fs->remove( $site_dir . '/user-docker-compose' );
			}
		} catch ( \Exception $e ) {
			EE::warning( sprintf( 'Could not put back the custom docker-compose files from %s: %s', $saved, $e->getMessage() ) );

			return false;
		}

		return true;
	}

	private function set_wp_config_db_constants() {
		$db_name     = $this->site_data['db_name'];
		$db_user     = $this->site_data['db_user'];
		$db_password = $this->site_data['db_password'];
		$db_host     = $this->site_data['db_host'];

		// The restored wp-config.php still has the backed-up site's credentials. Each value is read from a file in the
		// container (`\$(cat …)` runs there), so none of them passes the host shells of `ee shell --command` (BKP-15).
		$constants = [
			'DB_NAME'     => $db_name,
			'DB_USER'     => $db_user,
			'DB_PASSWORD' => $db_password,
			'DB_HOST'     => $db_host,
		];
		foreach ( $constants as $constant => $value ) {
			$value_file = $this->write_scratch_file( strtolower( $constant ), (string) $value );
			// `&&`: an unreadable file must fail the step, not set an empty value.
			$command = sprintf( 'value=\\$(cat /var/www/%s/%s) && wp config set %s \\"\\$value\\" --quiet', self::RESTORE_STAGE_DIR, strtolower( $constant ), $constant );
			$this->run_checked_shell_command( $command, sprintf( 'Failed to set %s in wp-config.', $constant ) );
			unlink( $value_file );
		}
	}

	private function restore_db( $sql_file, $container_path ) {
		EE::log( 'Restoring database.' );

		$sql_path = "/var/www/$container_path/" . basename( $sql_file ); // Use basename for safety

		// Keep mysql's stderr (it never echoes the password) so a failed import says why.
		// --loose-skip-print-query-on-error: a failing statement (site data) would otherwise be echoed into the error and the log.
		$restore_command = sprintf( 'mysql --defaults-extra-file=%s --loose-skip-print-query-on-error --skip-ssl %s < %s 2>&1', $this->write_mysql_defaults_file(), $this->get_shell_safe_db_name(), $sql_path );

		// A failed import must abort the restore (and roll it back) instead of being reported as success.
		$this->run_checked_shell_command( $restore_command, 'Database restore failed.' );
		$this->remove_mysql_defaults_files();
	}

	/**
	 * Write the site's DB credentials to a MySQL option file the php container reads, so no credential ever reaches
	 * a shell: `ee shell --command` runs through two shells on the host, where `$(…)` in a password ran as root (BKP-15).
	 *
	 * @return string Path of the file inside the container.
	 */
	private function write_mysql_defaults_file() {
		$name  = 'mysql-' . bin2hex( random_bytes( 6 ) ) . '.cnf';
		$quote = function ( $value ) {
			return '"' . str_replace( [ '\\', '"' ], [ '\\\\', '\\"' ], (string) $value ) . '"';
		};

		if ( ! $this->mysql_defaults_cleanup ) {
			register_shutdown_function( [ $this, 'remove_mysql_defaults_files' ] );
			$this->mysql_defaults_cleanup = true;
		}
		$this->mysql_defaults_files[] = $this->prepare_scratch_dir() . '/' . $name;

		$this->write_scratch_file(
			$name,
			sprintf( "[client]\nuser=%s\npassword=%s\nhost=%s\n", $quote( $this->site_data['db_user'] ), $quote( $this->site_data['db_password'] ), $quote( $this->site_data['db_host'] ) )
		);

		return '/var/www/' . self::RESTORE_STAGE_DIR . '/' . $name;
	}

	/**
	 * Shutdown safety net as well, so no credential file outlives the command.
	 */
	public function remove_mysql_defaults_files() {
		foreach ( $this->mysql_defaults_files as $file ) {
			if ( $this->path_exists( $file ) ) {
				unlink( $file );
			}
		}
		$this->mysql_defaults_files = [];

		$this->remove_empty_scratch_dir();
	}

	/**
	 * Shutdown safety net as well: a failed or interrupted backup leaves no DB dump in the site.
	 */
	public function remove_backup_dump() {
		if ( null !== $this->backup_dump_file && $this->path_exists( $this->backup_dump_file ) ) {
			unlink( $this->backup_dump_file );
		}
		$this->backup_dump_file = null;

		$this->remove_empty_scratch_dir();
	}

	/**
	 * A backup leaves no empty scratch dir behind in the site.
	 */
	private function remove_empty_scratch_dir() {
		$scratch = $this->get_restore_scratch_dir();
		if ( null === $this->restore_txn && ! is_link( $scratch ) && is_dir( $scratch ) && empty( $this->list_dir( $scratch ) ) ) {
			rmdir( $scratch );
		}
	}

	/**
	 * Empty the restore's download dir, EE_BACKUP_DIR/<site>/, except the DB dump `ee site update --ssl` keeps there
	 * (<site>.db) and tells the user to restore from.
	 */
	private function clear_download_dir() {
		$dir = EE_BACKUP_DIR . '/' . $this->site_data['site_url'];
		foreach ( $this->list_dir( $dir ) as $entry ) {
			if ( $this->site_data['site_url'] . '.db' !== $entry ) {
				$this->fs->remove( $dir . '/' . $entry );
			}
		}
		if ( is_dir( $dir ) && empty( $this->list_dir( $dir ) ) ) {
			rmdir( $dir );
		}
	}

	/**
	 * The php container's scratch dir, as a real directory it can write to. app/ belongs to the site's own user, who can
	 * put a symlink there that resolves anywhere on the host, so root checks it right before every use.
	 *
	 * @return string Host path, pinned (see pin_scratch_dir()).
	 */
	private function prepare_scratch_dir() {
		$scratch = $this->get_restore_scratch_dir();

		clearstatcache();
		if ( is_link( $scratch ) || ( file_exists( $scratch ) && ! is_dir( $scratch ) ) ) {
			unlink( $scratch );
		}
		if ( ! is_dir( $scratch ) && ! mkdir( $scratch, 0755 ) && ! is_dir( $scratch ) ) {
			$this->fail( sprintf( 'Could not create %s.', $scratch ) );
		}
		$pinned = $this->assert_scratch_dir();
		if ( ! $this->chown_to_site_user( $scratch ) ) {
			$this->fail( sprintf( 'Could not hand %s to the site user.', $scratch ) );
		}

		return $pinned;
	}

	/**
	 * Fail unless app/.ee-restore is still the real directory inside app/ (not a symlink the site put in its place).
	 *
	 * @return string The checked dir, pinned (see pin_scratch_dir()).
	 */
	private function assert_scratch_dir() {
		$scratch  = $this->get_restore_scratch_dir();
		$app_real = realpath( $this->get_site_app_dir() );

		clearstatcache();
		if ( is_link( $scratch ) || ! is_dir( $scratch ) || false === $app_real || realpath( $scratch ) !== $app_real . '/' . self::RESTORE_STAGE_DIR ) {
			$this->fail( sprintf( '%s is not a directory inside the site (it was replaced, e.g. by a symlink); stopping.', $scratch ) );
		}

		return $this->pin_scratch_dir( $app_real . '/' . self::RESTORE_STAGE_DIR );
	}

	/**
	 * The site can swap app/.ee-restore for a symlink between the check and the use, so root works through
	 * /proc/<pid>/fd/<n> of an open handle on the checked dir: wherever the site moves that dir, it stays in the site.
	 * The plain path where there is no /proc (macOS).
	 *
	 * @param string $real Real path the scratch dir must have.
	 *
	 * @return string
	 */
	private function pin_scratch_dir( $real ) {
		$pid = @readlink( '/proc/self' ); // phpcs:ignore Generic.PHP.NoSilencedErrors.Discouraged -- no /proc is handled.
		if ( false === $pid || ! preg_match( '/^\d+$/', $pid ) ) {
			return $this->get_restore_scratch_dir();
		}
		$fd_dir = '/proc/' . $pid . '/fd/';
		if ( null !== $this->scratch_pinned && @readlink( $this->scratch_pinned ) === $real ) { // phpcs:ignore Generic.PHP.NoSilencedErrors.Discouraged
			return $this->scratch_pinned;
		}

		// opendir() opens with O_DIRECTORY, so a FIFO or device swapped in is never opened.
		$handle = @opendir( $this->get_restore_scratch_dir() ); // phpcs:ignore Generic.PHP.NoSilencedErrors.Discouraged -- reported below.
		if ( false !== $handle ) {
			$this->scratch_handles[] = $handle;
			// A swap before the opendir() opened the symlink's target, whose path differs.
			foreach ( (array) scandir( $fd_dir ) as $fd ) {
				if ( preg_match( '/^\d+$/', $fd ) && @readlink( $fd_dir . $fd ) === $real ) { // phpcs:ignore Generic.PHP.NoSilencedErrors.Discouraged
					$this->scratch_pinned = $fd_dir . $fd;

					return $this->scratch_pinned;
				}
			}
		}
		$this->fail( sprintf( '%s is not a directory inside the site (it was replaced, e.g. by a symlink); stopping.', $this->get_restore_scratch_dir() ) );
	}

	/**
	 * Create a file only the container's site user can read, without following symlinks at the file or its dir.
	 *
	 * @param string $name    File name in the scratch dir.
	 * @param string $content Content.
	 *
	 * @return string Host path.
	 */
	private function write_scratch_file( $name, $content ) {
		$file = $this->prepare_scratch_dir() . '/' . $name;

		// Replaces a leftover or planted entry of that name, a link included.
		$write  = function ( $handle ) use ( $content ) {
			return strlen( $content ) === fwrite( $handle, $content );
		};
		$placed = $this->place_file( $file, 0600, $write );
		// A disk mounted on app/ itself: a restore refuses that layout, and a backup writes in place as it always did.
		if ( null === $placed ) {
			$placed = $this->write_file_in_place( $file, $write );
		}
		if ( ! $placed ) {
			$this->fail( sprintf( 'Could not write %s.', $file ) );
		}
		if ( ! $this->chown_to_site_user( $file ) ) {
			unlink( $file );
			$this->fail( sprintf( 'Could not hand %s to the site user.', $file ) );
		}

		return $file;
	}

	/**
	 * The way scratch files were written before place_file(): the leftover goes, then a new file. Weaker (fopen()'s 'x'
	 * follows a dangling link planted in between), only for layouts where place_file() can't work.
	 *
	 * @param string   $file  Path in the scratch dir.
	 * @param callable $write Gets the open handle.
	 *
	 * @return bool
	 */
	private function write_file_in_place( $file, callable $write ) {
		if ( $this->path_exists( $file ) ) {
			unlink( $file );
		}
		$umask  = umask( 0077 );
		$handle = @fopen( $file, 'x' ); // phpcs:ignore Generic.PHP.NoSilencedErrors.Discouraged -- reported by the caller.
		umask( $umask );

		return false !== $handle && false !== $write( $handle ) && fclose( $handle );
	}

	/**
	 * chown to www-data without following symlinks (-h, and -R never follows them).
	 *
	 * @param string $path      Host path.
	 * @param bool   $recursive Whole tree.
	 *
	 * @return bool
	 */
	private function chown_to_site_user( $path, $recursive = false ) {
		// Docker Desktop maps file ownership itself, and macOS has no www-data user.
		if ( IS_DARWIN ) {
			return true;
		}

		return EE::exec( sprintf( 'chown %s www-data:www-data %s', $recursive ? '-R' : '-h', escapeshellarg( $path ) ) );
	}

	/**
	 * Remove the scratch dir without following symlinks: a symlink is unlinked, a directory goes with `rm -rf`, which
	 * doesn't follow links it meets while deleting.
	 */
	private function remove_scratch_dir() {
		$scratch = $this->get_restore_scratch_dir();

		clearstatcache();
		if ( is_link( $scratch ) || is_file( $scratch ) ) {
			unlink( $scratch );
		} elseif ( is_dir( $scratch ) ) {
			EE::exec( sprintf( 'rm -rf %s', escapeshellarg( $scratch ) ) );
		}
	}

	/**
	 * EE::error() normally; an exception inside shutdown handlers, where exiting would skip the remaining handlers.
	 *
	 * @param string $message Message.
	 */
	private function fail( $message ) {
		if ( $this->in_shutdown ) {
			throw new \RuntimeException( $message );
		}
		EE::error( $message );
	}

	/**
	 * The DB name goes into container commands as is, so it must not hold anything a shell would interpret.
	 *
	 * @return string
	 */
	private function get_shell_safe_db_name() {
		$db_name = (string) $this->site_data['db_name'];

		if ( ! preg_match( self::SHELL_SAFE_DB_NAME, $db_name ) ) {
			$this->capture_error( 'Unsupported database name', self::ERROR_TYPE_VALIDATION, 1005 );
			EE::error( sprintf( 'The database name "%s" contains characters that are not supported for backup and restore.', $db_name ) );
		}

		return $db_name;
	}

	/**
	 * Run a command inside the site container via `ee shell` and abort on failure.
	 *
	 * EE::run_command() does not surface the in-container command's exit code, so
	 * critical restore steps are launched as a child `ee shell` process (which exits
	 * non-zero when the command fails) and the return code is checked here.
	 *
	 * @param string $command       Command to run inside the container.
	 * @param string $error_message Message for EE::error() if the command fails.
	 *
	 * @return object The finished process (stdout, stderr).
	 */
	private function run_checked_shell_command( $command, $error_message ) {
		$output = $this->launch_ee_shell( $command );

		if ( $output->return_code ) {
			EE::error( $error_message . ' ' . trim( $output->stdout . ' ' . $output->stderr ) );
		}

		return $output;
	}

	/**
	 * html and php sites: the archive is app/ as a whole (plus sql/<site>.sql), swapped in as a whole.
	 *
	 * @param string $backup_dir Local directory holding the downloaded backup.
	 */
	private function restore_site( $backup_dir ) {
		$backup_app = $this->get_downloaded_archive( $backup_dir );

		$this->begin_restore_transaction( $backup_app, 0 );

		EE::log( 'Restoring site files.' );
		$this->extract_to_stage( $backup_app, $this->restore_txn['new'] );
		$this->stage_db_dump( $this->restore_txn['new'] . '/sql' );
		$this->plan_app_swap();

		$this->apply_restore_transaction( $backup_dir );
	}

	/**
	 * WordPress: backup format 2 is app/ without core (swapped in as a whole, core downloaded next to it);
	 * older backups hold only wp-config.php, wp-content and the DB, which replace just those parts.
	 *
	 * @param string $backup_dir Local directory holding the downloaded backup.
	 */
	private function restore_wp( $backup_dir ) {
		$backup_app = $this->get_downloaded_archive( $backup_dir );
		$format     = (int) ( isset( $this->restore_metadata['backup_format'] ) ? $this->restore_metadata['backup_format'] : 1 );

		if ( $format >= 2 ) {
			$wp_root = $this->get_backup_wp_root();
			// No version is needed (and none may be known) when core is in the archive.
			$wp_version = '' === $wp_root ? '' : $this->get_backup_wp_version( $backup_dir, $backup_app );

			$this->begin_restore_transaction( $backup_app, '' === $wp_root ? 0 : self::WP_CORE_SIZE_ESTIMATE );

			EE::log( 'Restoring site files.' );
			$this->extract_to_stage( $backup_app, $this->restore_txn['new'] );
			$this->stage_db_dump( $this->restore_txn['new'] . '/sql' );
			if ( '' !== $wp_root ) {
				$this->stage_wp_core( $wp_version, $wp_root, false );
			}
			$this->plan_app_swap();
		} else {
			// Where develop's backup took wp-content from (it also looked in <public dir>/current).
			$wp_root = $this->get_wp_root_rel( false );
			if ( null === $wp_root ) {
				$wp_root = trim( str_replace( '/var/www/', '', $this->site_data['site_container_fs_path'] ), '/' );
			}

			// These backups hold no core; without a version the current core stays.
			$wp_version = $this->get_backup_wp_version( $backup_dir, $backup_app, false );
			$this->begin_restore_transaction( $backup_app, '' === $wp_version ? 0 : self::WP_CORE_SIZE_ESTIMATE );

			EE::log( 'Restoring site files.' );
			$this->stage_legacy_wp_archive( $backup_app, $wp_root );
			if ( '' === $wp_version ) {
				EE::warning( 'The backup does not record its WordPress version, so the current WordPress core is kept.' );
			} else {
				$this->stage_wp_core( $wp_version, $wp_root, true );
			}
		}

		$this->apply_restore_transaction( $backup_dir );
	}

	/**
	 * @param string $backup_dir Local directory holding the downloaded backup.
	 *
	 * @return string Path of the site archive.
	 */
	private function get_downloaded_archive( $backup_dir ) {
		$backup_app = $backup_dir . '/' . $this->site_data['site_url'] . '.zip';

		if ( ! $this->fs->exists( $backup_app ) ) {
			$this->rclone_download( $backup_dir );
		}
		if ( ! $this->fs->exists( $backup_app ) ) {
			EE::error( sprintf( 'The backup has no site archive (%s). The site was not changed.', basename( $backup_app ) ) );
		}

		return $backup_app;
	}

	/**
	 * WordPress version of the backup, validated before anything is changed.
	 *
	 * @param string $backup_dir Local directory holding the downloaded backup.
	 * @param string $backup_app Site archive.
	 *
	 * @return string
	 */
	private function get_backup_wp_version( $backup_dir, $backup_app, $required = true ) {
		$meta_file = $backup_dir . '/meta.json';

		// Format 2 uploads meta.json next to the archive; older backups keep it inside.
		if ( ! $this->fs->exists( $meta_file ) ) {
			EE::exec( sprintf( 'unzip -o %s meta.json -d %s', escapeshellarg( $backup_app ), escapeshellarg( $backup_dir ) ) );
		}

		$meta_data = $this->fs->exists( $meta_file ) ? json_decode( (string) file_get_contents( $meta_file ), true ) : null;
		// Only [0-9A-Za-z.-]: the version ends up in a shell command in the container.
		$wp_version = is_array( $meta_data ) && isset( $meta_data['wordpressVersion'] ) ? preg_replace( '/[^0-9A-Za-z.\-]/', '', (string) $meta_data['wordpressVersion'] ) : '';

		// '-' is what backup_site_details() stores when WP-CLI failed.
		if ( '' === $wp_version || '-' === $wp_version ) {
			if ( ! $required ) {
				return '';
			}
			EE::error( 'Backup metadata (meta.json) is missing or has no WordPress version. The site was not changed.' );
		}

		return $wp_version;
	}

	/**
	 * WordPress root recorded by a format 2 backup, relative to app/ ('' = core is inside the archive).
	 *
	 * @return string
	 */
	private function get_backup_wp_root() {
		$wp_root = trim( (string) ( isset( $this->restore_metadata['wp_root'] ) ? $this->restore_metadata['wp_root'] : '' ), '/' );

		// Only used in PHP file operations (no shell), checked again with realpath() in stage_wp_core().
		if ( preg_match( '#[\x00-\x1f]|(^|/)\.\.?(/|$)#', $wp_root ) ) {
			EE::error( 'Backup metadata has an invalid wp_root. The site was not changed.' );
		}

		return $wp_root;
	}

	/**
	 * Start a restore: nothing live changes until apply_restore_transaction(), and every change after that is undone
	 * on failure (rollback_restore_on_shutdown()) or, after a kill, by the next restore (recover_interrupted_restore()).
	 *
	 * @param string $backup_app  Site archive.
	 * @param int    $extra_bytes Space needed on top of the extracted archive.
	 */
	private function begin_restore_transaction( $backup_app, $extra_bytes ) {
		$app_dir = $this->get_site_app_dir();
		$stage   = $this->get_restore_stage_dir();

		$this->check_restore_disk_space( $backup_app, $app_dir, $extra_bytes );

		// Renaming a directory moves any mount below it along with the old files, and the cleanup would then empty it.
		$mounts = $this->get_mount_points_under( $app_dir );
		if ( ! empty( $mounts ) ) {
			EE::error( sprintf( "These mount points are inside the site directory:\n%s\nUnmount them before a restore. The site was not changed.", implode( "\n", $mounts ) ) );
		}

		$this->remove_scratch_dir();
		if ( ! $this->remove_paths( [ $stage, $this->get_compose_snapshot_dir() ] ) ) {
			EE::error( sprintf( 'Could not clear %s from an earlier restore. The site was not changed.', $stage ) );
		}
		$this->fs->mkdir( [ $stage . '/new', $stage . '/old' ], 0700 );

		$this->restore_txn = [
			'stage'    => $stage,
			'new'      => $stage . '/new',
			'pairs'    => [],
			'db'       => 'none',
			'conf'     => false,
			'php_conf' => false,
			'compose'  => false,
		];
		$this->write_restore_journal();
	}

	/**
	 * Private staging dir on the filesystem of app/: on Linux the htdocs volume's own dir (root only, not in any
	 * container), on macOS the site dir. Falls back to app/ itself when that isn't possible.
	 * A bind mount at app/ shares the device but not the mount: rename() then copies and follows the site's links.
	 *
	 * @return string
	 */
	private function get_restore_stage_dir() {
		$app_dir  = $this->get_site_app_dir();
		$app_real = realpath( $app_dir );

		if ( false !== $app_real ) {
			$parent     = dirname( $app_real );
			// Both exist: realpath() resolved them.
			$parent_stat = stat( $parent );
			$app_stat    = stat( $app_real );
			if ( $parent_stat['dev'] === $app_stat['dev'] && is_writable( $parent ) && ! in_array( $app_real, $this->get_mount_points(), true ) ) {
				return $parent . '/' . self::RESTORE_STAGE_DIR;
			}
		}

		return $app_dir . '/' . self::RESTORE_STAGE_DIR . '/stage';
	}

	/**
	 * A stage inside app/ (the fallback): the site's containers can write there, so nothing in it is trusted.
	 *
	 * @param string $stage Stage dir, as get_restore_stage_dir() returns it or as an older journal recorded it.
	 *
	 * @return bool
	 */
	private function is_stage_in_site( $stage ) {
		$app  = $this->get_site_app_dir();
		$real = realpath( $app );

		return 0 === strpos( $stage, $app . '/' ) || ( false !== $real && 0 === strpos( $stage, $real . '/' ) );
	}

	/**
	 * Dir the php container reads and writes during a restore (core download, DB dumps); /var/www/.ee-restore inside.
	 *
	 * @return string
	 */
	private function get_restore_scratch_dir() {
		return $this->get_site_app_dir() . '/' . self::RESTORE_STAGE_DIR;
	}

	/**
	 * @param string $dir Directory.
	 *
	 * @return string[] Mount points strictly below $dir (Linux; none elsewhere).
	 */
	private function get_mount_points_under( $dir ) {
		$real = realpath( $dir );

		return false === $real ? [] : array_values(
			array_filter(
				$this->get_mount_points(),
				function ( $point ) use ( $real ) {
					return 0 === strpos( $point, $real . '/' );
				}
			)
		);
	}

	/**
	 * @return string[] Every mount point (Linux; none elsewhere).
	 */
	private function get_mount_points() {
		$mounts = [];
		$info   = is_readable( '/proc/self/mountinfo' ) ? file( '/proc/self/mountinfo', FILE_IGNORE_NEW_LINES ) : [];

		foreach ( $info as $line ) {
			$fields = explode( ' ', $line );
			if ( ! isset( $fields[4] ) ) {
				continue;
			}
			// Spaces and friends are octal-escaped (\040).
			$point = preg_replace_callback(
				'/\\\\([0-7]{3})/',
				function ( $m ) {
					return chr( octdec( $m[1] ) );
				},
				$fields[4]
			);
			$mounts[] = $point;
		}

		return $mounts;
	}

	private function get_restore_journal_file() {
		return EE_BACKUP_DIR . '/' . $this->site_data['site_url'] . '.restore.json';
	}

	private function write_restore_journal() {
		$journal = json_encode( $this->restore_txn, JSON_PRETTY_PRINT );
		$this->fs->dumpFile( $this->get_restore_journal_file(), $journal );
		// Second copy with the files it describes, in case EE_BACKUP_DIR is cleaned by hand; only where the site can't forge it.
		if ( ! $this->is_stage_in_site( $this->restore_txn['stage'] ) ) {
			$this->fs->dumpFile( $this->restore_txn['stage'] . '/journal.json', $journal );
		}
	}

	/**
	 * Journal files that may describe a restore: EE_BACKUP_DIR's, else the stage copy when the site can't write it.
	 *
	 * @return string[]
	 */
	private function get_trusted_restore_journal_files() {
		$stage = $this->get_restore_stage_dir();
		$files = [ $this->get_restore_journal_file() ];
		if ( ! $this->is_stage_in_site( $stage ) ) {
			$files[] = $stage . '/journal.json';
		}

		return $files;
	}

	/**
	 * Journal of an unfinished restore that changed the site, or null.
	 *
	 * @return array|null
	 */
	private function read_unfinished_restore_journal() {
		foreach ( $this->get_trusted_restore_journal_files() as $file ) {
			$journal = $this->read_restore_journal( $file );
			if ( null === $journal ) {
				continue;
			}
			// The first readable one decides: EE_BACKUP_DIR's is written first, so it is never behind the stage copy.
			// A committed journal, or one without its stage dir (a deleted site), leaves nothing to roll back.
			if ( ! empty( $journal['committed'] ) || ! is_dir( $journal['stage'] ) || ! $this->restore_has_changes( $journal ) ) {
				return null;
			}

			return $journal;
		}

		return null;
	}

	/**
	 * Refuse to extract a backup that doesn't fit next to the current files, which stay until the restore is done (BKP-6).
	 *
	 * @param string $backup_app  Site archive.
	 * @param string $app_dir     Site app/ dir.
	 * @param int    $extra_bytes Space needed on top of the extracted archive.
	 */
	private function check_restore_disk_space( $backup_app, $app_dir, $extra_bytes ) {
		$listing = EE::launch( sprintf( 'unzip -Zt %s', escapeshellarg( $backup_app ) ) );

		if ( $listing->return_code || ! preg_match( '/([0-9]+) bytes uncompressed/', $listing->stdout, $matches ) ) {
			EE::error( sprintf( 'Could not read the backup archive %s; it may be corrupt. The site was not changed.', basename( $backup_app ) ) );
		}

		$required = (float) $matches[1] + $extra_bytes;
		if ( ! empty( $this->site_data['db_name'] ) ) {
			$required += $this->get_db_size(); // Copy of the current DB, kept for a rollback.
		}
		$required = (int) ceil( $required * 1.1 );

		$free_space = disk_free_space( $app_dir );
		if ( false === $free_space ) {
			EE::error( 'Unable to determine free disk space for the site directory.' );
		}

		EE::debug( sprintf( 'Restore needs %d bytes next to the site files, %d free.', $required, $free_space ) );

		if ( $required > $free_space ) {
			EE::error(
				sprintf(
					"Not enough disk space to restore the backup next to the current site files.\n" .
					"Required: %s (%s bytes)\n" .
					"Available: %s (%s bytes)\n" .
					'Please free up some space and try again. The site was not changed.',
					$this->format_bytes( $required ),
					number_format( $required ),
					$this->format_bytes( $free_space ),
					number_format( $free_space )
				)
			);
		}
	}

	/**
	 * @param string   $zip      Archive.
	 * @param string   $dest     Directory to extract into.
	 * @param string[] $patterns Entries to extract (all when empty).
	 * @param string[] $excludes Entries to skip.
	 *
	 * @return bool False when no entry matched $patterns.
	 */
	private function extract_to_stage( $zip, $dest, $patterns = [], $excludes = [] ) {
		$command = sprintf( 'unzip -qq -o %s', escapeshellarg( $zip ) );
		foreach ( $patterns as $pattern ) {
			$command .= ' ' . escapeshellarg( $pattern );
		}
		if ( ! empty( $excludes ) ) {
			$command .= ' -x';
			foreach ( $excludes as $exclude ) {
				$command .= ' ' . escapeshellarg( $exclude );
			}
		}
		// No stdin: on a full disk unzip asks "Continue? (y/n)" and would wait on the user's terminal.
		$command .= ' -d ' . escapeshellarg( $dest ) . ' < /dev/null';

		$result = EE::launch( $command );

		// unzip: 1 = warnings only, 11 = no matching entry.
		if ( 11 === $result->return_code && ! empty( $patterns ) ) {
			return false;
		}
		if ( $result->return_code > 1 ) {
			EE::error( sprintf( 'Failed to extract the backup archive (unzip exit code %d). %s', $result->return_code, trim( $result->stdout . ' ' . $result->stderr ) ) );
		}

		return true;
	}

	/**
	 * Move the backup's DB dump out of the staged files.
	 *
	 * @param string $sql_dir Directory the archive's sql/ was extracted to.
	 */
	private function stage_db_dump( $sql_dir ) {
		if ( empty( $this->site_data['db_name'] ) ) {
			return;
		}

		$dump = $sql_dir . '/' . $this->site_data['site_url'] . '.sql';
		clearstatcache();
		if ( ! $this->path_exists( $dump ) ) {
			EE::error( sprintf( 'The backup has no database dump (sql/%s). The site was not changed.', basename( $dump ) ) );
		}
		// An empty dump imports as a no-op, which would restore the files over the current DB (older releases backed up a failed mysqldump).
		if ( is_link( $dump ) || ! is_file( $dump ) || 0 === filesize( $dump ) ) {
			EE::error( sprintf( 'The database dump in the backup (sql/%s) is empty or not a regular file. The site was not changed.', basename( $dump ) ) );
		}

		$this->rename_or_fail( $dump, $this->restore_txn['stage'] . '/db.sql' );
		// Only the dump is ours; a site's own sql/ dir stays.
		if ( is_dir( $sql_dir ) && empty( $this->list_dir( $sql_dir ) ) ) {
			rmdir( $sql_dir );
		}

		$this->restore_txn['has_db'] = true;
	}

	/**
	 * Swap every top-level entry of app/ (dotfiles included, BKP-14) for the staged one; entries missing from the backup go.
	 */
	private function plan_app_swap() {
		$app_dir = $this->get_site_app_dir();
		$new     = $this->restore_txn['new'];
		$names   = array_unique( array_merge( $this->list_dir( $app_dir ), $this->list_dir( $new ) ) );
		sort( $names );

		foreach ( $names as $name ) {
			if ( self::RESTORE_STAGE_DIR !== $name ) {
				$this->add_restore_pair( $app_dir . '/' . $name, $new . '/' . $name );
			}
		}
		$this->restore_replaced_app = true;
	}

	/**
	 * Stage a pre-format-2 WordPress archive: wp-config.php, wp-content and the DB replace only those parts of the site.
	 *
	 * @param string $backup_app Site archive.
	 * @param string $wp_root    WordPress root relative to app/.
	 */
	private function stage_legacy_wp_archive( $backup_app, $wp_root ) {
		$app_dir  = $this->get_site_app_dir();
		$stage    = $this->restore_txn['stage'];
		$new_root = $this->restore_txn['new'] . '/' . $wp_root;
		$live_wc  = $app_dir . '/' . $wp_root . '/wp-content';
		$live_up  = $live_wc . '/uploads';
		$new_wc   = $new_root . '/wp-content';
		$new_up   = $new_wc . '/uploads';

		$this->fs->mkdir( $new_root );

		// Never the wp-content/uploads symlink entry some 7-Zip builds stored: restoring it made an uploads/uploads loop (BKP-10).
		if ( ! $this->extract_to_stage( $backup_app, $new_root, [ 'wp-content/*' ], [ 'wp-content/uploads' ] ) ) {
			EE::error( 'The backup archive has no wp-content directory. The site was not changed.' );
		}

		// wp-config.php was taken from one level above the WordPress root.
		if ( $this->extract_to_stage( $backup_app, dirname( $new_root ), [ 'wp-config.php' ] ) ) {
			$this->add_restore_pair( dirname( $app_dir . '/' . $wp_root ) . '/wp-config.php', dirname( $new_root ) . '/wp-config.php' );
		}

		if ( ! empty( $this->site_data['db_name'] ) ) {
			$this->extract_to_stage( $backup_app, $stage, [ 'sql/' . $this->site_data['site_url'] . '.sql' ] );
			$this->stage_db_dump( $stage . '/sql' );
		}

		$keep_live_uploads = false;
		if ( is_link( $live_up ) ) {
			$keep_live_uploads = true;
			$target            = realpath( $live_up );
			$app_real          = realpath( $app_dir );
			$wc_real           = realpath( $live_wc );

			if ( ! $this->path_exists( $new_up ) ) {
				EE::warning( 'The backup has no uploaded files (only the wp-content/uploads symlink); the current uploads are kept.' );
			} elseif ( false !== $target && is_dir( $target ) && 0 === strpos( $target, $app_real . '/' ) && ( false === $wc_real || 0 !== strpos( $target . '/', $wc_real . '/' ) ) ) {
				// The files go where the link points, swapped like the rest.
				$this->rename_or_fail( $new_up, $stage . '/uploads' );
				$this->add_restore_pair( $target, $stage . '/uploads' );
			} else {
				// Inside wp-content they are already in the archive; outside the site they are not written through the link.
				$this->fs->remove( $new_up );
				if ( false === $target || 0 !== strpos( $target, $app_real . '/' ) ) {
					EE::warning( sprintf( 'wp-content/uploads links outside the site (%s); the uploaded files in the backup were not restored.', readlink( $live_up ) ) );
				}
			}
		} elseif ( ! $this->path_exists( $new_up ) && $this->path_exists( $live_up ) ) {
			$keep_live_uploads = true;
			EE::warning( 'The backup has no uploaded files; the current uploads are kept.' );
		}

		if ( $keep_live_uploads ) {
			// Moved aside, then back into the restored wp-content.
			$aside = count( $this->restore_txn['pairs'] );
			$this->add_restore_pair( $live_up );
			$this->add_restore_pair( $live_wc, $new_wc );
			$this->add_restore_pair( $live_up, $this->restore_txn['pairs'][ $aside ]['old'] );
		} else {
			$this->add_restore_pair( $live_wc, $new_wc );
		}
	}

	/**
	 * Download WordPress core in the container and move it into the staged WordPress root.
	 *
	 * @param string $wp_version Version from meta.json.
	 * @param string $wp_root    WordPress root relative to app/.
	 * @param bool   $legacy     Also swap each core entry of the live site (pre-format-2 backups).
	 */
	private function stage_wp_core( $wp_version, $wp_root, $legacy ) {
		$new_root = $this->restore_txn['new'] . '/' . $wp_root;

		// Check the deepest existing part first: a symlink from the archive must not make root create dirs elsewhere.
		$real_new = realpath( $this->restore_txn['new'] );
		$existing = $new_root;
		while ( ! $this->path_exists( $existing ) ) {
			$existing = dirname( $existing );
		}
		$real_existing = realpath( $existing );
		if ( false === $real_existing || ( $real_existing !== $real_new && 0 !== strpos( $real_existing, $real_new . '/' ) ) ) {
			EE::error( 'The WordPress root of the backup is outside the site. The site was not changed.' );
		}

		$this->fs->mkdir( $new_root );
		$real_root = realpath( $new_root );
		if ( false === $real_root || ( $real_root !== $real_new && 0 !== strpos( $real_root, $real_new . '/' ) ) ) {
			EE::error( 'The WordPress root of the backup is outside the site. The site was not changed.' );
		}
		// Only the download dir goes to the site user; a fallback stage inside the scratch dir stays root's.
		$core_dir = $this->prepare_scratch_dir() . '/core';
		if ( ! mkdir( $core_dir, 0755 ) || ! $this->chown_to_site_user( $core_dir ) ) {
			EE::error( 'Failed to prepare the WordPress core download. The site was not changed.' );
		}

		// Same download, extraction and checksum gate as site creation, but into the private core dir.
		$core_download_command = \EE\Site\Utils\get_wp_core_download_command(
			'/var/www/' . self::RESTORE_STAGE_DIR . '/core',
			[
				'version' => $wp_version,
				'force'   => true,
			]
		);
		$result = $this->run_checked_shell_command( $core_download_command, 'Failed to download WordPress core for restore. The site was not changed.' );
		// The output is captured, so pass on the checksum gate's warning (checksums unavailable from WordPress.org).
		if ( preg_match_all( '/^Warning: Could not verify WordPress core checksums.*$/m', $result->stdout . "\n" . $result->stderr, $warnings ) ) {
			foreach ( array_unique( $warnings[0] ) as $warning ) {
				EE::warning( substr( $warning, strlen( 'Warning: ' ) ) );
			}
		}

		// Out of the site user's reach before anything in it is listed or moved.
		$this->assert_scratch_dir();
		$downloaded = $this->restore_txn['stage'] . '/core';
		$this->rename_or_fail( $core_dir, $downloaded );
		if ( is_link( $downloaded ) || ! is_dir( $downloaded ) ) {
			EE::error( 'The WordPress core download is not a directory. The site was not changed.' );
		}

		$core_entries = array_diff( $this->list_dir( $downloaded ), [ 'wp-content' ] );
		if ( ! in_array( 'wp-includes', $core_entries, true ) ) {
			EE::error( 'The WordPress core download is incomplete. The site was not changed.' );
		}

		foreach ( $core_entries as $entry ) {
			if ( $this->path_exists( $new_root . '/' . $entry ) ) {
				$this->fs->remove( $new_root . '/' . $entry );
			}
			$this->rename_or_fail( $downloaded . '/' . $entry, $new_root . '/' . $entry );
		}
		$this->fs->remove( $downloaded );

		if ( $legacy ) {
			$live_root = $this->get_site_app_dir() . '/' . $wp_root;
			foreach ( array_unique( array_merge( $core_entries, self::WP_CORE_ENTRIES ) ) as $entry ) {
				$this->add_restore_pair( $live_root . '/' . $entry, $new_root . '/' . $entry );
			}
		}
	}

	/**
	 * Replace the live files, DB and config with the staged ones; any failure from here on is rolled back.
	 *
	 * @param string $backup_dir Local directory holding the downloaded backup.
	 */
	private function apply_restore_transaction( $backup_dir ) {
		$stage = $this->restore_txn['stage'];

		if ( ! $this->chown_to_site_user( $this->restore_txn['new'], true ) || ( $this->fs->exists( $stage . '/uploads' ) && ! $this->chown_to_site_user( $stage . '/uploads', true ) ) ) {
			EE::error( 'Failed to set the owner of the restored files. The site was not changed.' );
		}

		if ( ! empty( $this->restore_txn['has_db'] ) ) {
			$this->snapshot_current_db();

			$this->move_db_dump( $stage . '/db.sql', $this->assert_scratch_dir() . '/db.sql' );
			$this->restore_txn['db'] = 'importing';
			$this->write_restore_journal();
			$this->restore_db( 'db.sql', self::RESTORE_STAGE_DIR );
		}

		$this->swap_in_restore_pairs();

		if ( 'wp' === $this->site_data['site_type'] ) {
			$this->ensure_wp_cli_yml();
			$this->set_wp_config_db_constants();
		}

		$this->snapshot_site_config();
		$this->restore_nginx_conf( $backup_dir );
		if ( in_array( $this->site_data['site_type'], [ 'php', 'wp' ], true ) ) {
			$this->restore_php_conf( $backup_dir );
		}
		$this->check_restored_nginx_conf();
		$this->restore_custom_docker_compose( $backup_dir );

		$this->commit_restore_transaction();

		if ( $this->sid_settings_notice ) {
			list( $is_warning, $message ) = $this->sid_settings_notice;
			$this->sid_settings_notice    = null;
			if ( $is_warning ) {
				EE::warning( $message );
			} else {
				EE::log( $message );
			}
		}

		if ( 'wp' === $this->site_data['site_type'] ) {
			$flush = $this->launch_ee_shell( 'wp cache flush --skip-plugins --skip-themes' );
			if ( $flush->return_code ) {
				EE::warning( 'Could not flush the WordPress object cache.' );
			}
		}
	}

	/**
	 * The restart/reload after the commit would refuse a config nginx rejects, with nothing left to roll back.
	 */
	private function check_restored_nginx_conf() {
		$test = EE::launch( 'docker-compose -f docker-compose.yml exec -T nginx nginx -t', false, true, [], null, $this->site_data['site_fs_path'] );
		if ( $test->return_code ) {
			EE::error( 'The nginx configuration in the backup fails `nginx -t`: ' . trim( $test->stderr ) );
		}
	}

	/**
	 * Dump the current DB so a failed restore can put it back.
	 */
	private function snapshot_current_db() {
		EE::log( 'Saving the current database.' );

		$scratch = $this->prepare_scratch_dir();

		$command = sprintf( 'mysqldump --defaults-extra-file=%s --skip-ssl --single-transaction %s > /var/www/%s/db-before.sql', $this->write_mysql_defaults_file(), $this->get_shell_safe_db_name(), self::RESTORE_STAGE_DIR );
		$result  = $this->launch_ee_shell( $command );
		$this->remove_mysql_defaults_files();

		clearstatcache();
		if ( $result->return_code || ! is_file( $scratch . '/db-before.sql' ) || 0 === filesize( $scratch . '/db-before.sql' ) ) {
			EE::error( 'Could not save the current database before the restore. The site was not changed. ' . trim( $result->stderr ) );
		}

		// Out of the container's reach; a rollback reads it through a hard link, so it never leaves the stage.
		$saved = $this->restore_txn['stage'] . '/db-before.sql';
		$this->move_db_dump( $scratch . '/db-before.sql', $saved );
		// The site user could have left a symlink of that name; chown() and chmod() would follow it.
		if ( is_link( $saved ) || ! is_file( $saved ) ) {
			EE::error( 'The saved copy of the current database is not a regular file. The site was not changed.' );
		}
		chown( $saved, 0 );
		chmod( $saved, 0600 );
		$this->restore_txn['db'] = 'saved';
		$this->write_restore_journal();
	}

	private function move_db_dump( $from, $to ) {
		// Checked right before the rename: moving into or out of a replaced scratch dir would touch whatever it points to.
		$scratch = $this->assert_scratch_dir();
		$this->rename_or_fail( $from, $to );
		if ( 0 === strpos( $to, $scratch . '/' ) ) {
			$this->chown_to_site_user( $to );
		}
	}

	/**
	 * Copy the site's nginx config so a rollback can put it back; restore_php_conf() saves the php config.
	 */
	private function snapshot_site_config() {
		$config_dir = EE_ROOT_DIR . '/sites/' . $this->site_data['site_url'] . '/config';
		$saved_dir  = $this->restore_txn['stage'] . '/config-before';

		if ( is_dir( $config_dir . '/nginx' ) ) {
			$this->fs->mkdir( $saved_dir . '/nginx' );
			$this->exec_or_fail( sprintf( 'rsync -a %s/ %s/', escapeshellarg( $config_dir . '/nginx' ), escapeshellarg( $saved_dir . '/nginx' ) ), 'Could not save the current site configuration.' );
		}

		$this->restore_txn['conf'] = true;
		$this->write_restore_journal();
	}

	private function swap_in_restore_pairs() {
		foreach ( $this->restore_txn['pairs'] as $i => $pair ) {
			$has_new = null !== $pair['new'] && $this->path_exists( $pair['new'] );
			// Nothing to move out of a directory that doesn't exist, and nothing to put there.
			if ( ! $has_new && ! is_dir( dirname( $pair['live'] ) ) ) {
				continue;
			}
			// Never exits inside: exit() skips in_live_dir()'s finally and would leave the process in the site's directory.
			$failed = $this->in_live_dir(
				$pair['live'],
				function ( $name ) use ( $i, $pair, $has_new ) {
					if ( $this->path_exists( $name ) ) {
						$this->set_restore_pair_state( $i, 'out' );
						if ( ! $this->rename_quietly( $name, $pair['old'] ) ) {
							return [ $pair['live'], $pair['old'] ];
						}
					}
					if ( $has_new ) {
						$this->set_restore_pair_state( $i, 'in' );
						if ( ! $this->rename_quietly( $pair['new'], $name ) ) {
							return [ $pair['new'], $pair['live'] ];
						}
					}

					return [];
				},
				$has_new
			);
			if ( null === $failed ) {
				$this->fail( sprintf( '%s leads outside the site (a symlink to another directory?), so the restore stopped.', dirname( $pair['live'] ) ) );
			}
			if ( $failed ) {
				$this->fail( vsprintf( 'Failed to move %s to %s.', $failed ) );
			}
		}
	}

	/**
	 * Stop unless the directory of a live path (its nearest existing one) resolves inside app/: the site can make a directory
	 * there a symlink to another site's files, which root would then move aside and delete.
	 *
	 * @param string $live Live path below app/.
	 */
	private function assert_live_path_in_app( $live ) {
		$app_real = realpath( $this->get_site_app_dir() );
		$dir      = dirname( $live );
		clearstatcache();
		while ( ! $this->path_exists( $dir ) && dirname( $dir ) !== $dir ) {
			$dir = dirname( $dir );
		}
		$real = realpath( $dir );
		if ( false === $app_real || false === $real || ( $real !== $app_real && 0 !== strpos( $real, $app_real . '/' ) ) ) {
			$this->fail( sprintf( '%s leads outside the site (a symlink to another directory?), so the restore stopped.', dirname( $live ) ) );
		}
	}

	/**
	 * Run $fn( basename of $live ) inside $live's directory, entered with chdir() and checked with getcwd() to be app/ or
	 * below, so a directory the site swaps for a symlink afterwards can't redirect the relative renames $fn makes.
	 * With $create, missing directories are made one level at a time the same way.
	 *
	 * @param string   $live   Live path below app/.
	 * @param callable $fn     Gets the entry name.
	 * @param bool     $create Create the directory when it is missing.
	 *
	 * @return mixed|null What $fn returned, or null when the directory is missing or not inside app/.
	 */
	private function in_live_dir( $live, callable $fn, $create = false ) {
		$app_real = realpath( $this->get_site_app_dir() );
		$cwd      = getcwd();
		$missing  = [];
		$dir      = dirname( $live );
		clearstatcache();
		while ( ! is_dir( $dir ) && dirname( $dir ) !== $dir ) {
			array_unshift( $missing, basename( $dir ) );
			$dir = dirname( $dir );
		}
		$inside = function () use ( $app_real ) {
			$here = getcwd();

			return false !== $app_real && false !== $here && ( $here === $app_real || 0 === strpos( $here, $app_real . '/' ) );
		};

		try {
			$entered = ( $create || empty( $missing ) ) && @chdir( $dir ) && $inside(); // phpcs:ignore Generic.PHP.NoSilencedErrors.Discouraged -- false is the answer.
			foreach ( $missing as $name ) {
				// mkdir() never follows a link at $name; chdir() would, and the check then fails.
				$entered = $entered && ( @mkdir( $name, 0755 ) || is_dir( $name ) ) && @chdir( $name ) && $inside(); // phpcs:ignore Generic.PHP.NoSilencedErrors.Discouraged
			}

			return $entered ? $fn( basename( $live ) ) : null;
		} finally {
			// Never left in the site's directory, also when the starting one is gone.
			chdir( false !== $cwd && is_dir( $cwd ) ? $cwd : EE_ROOT_DIR );
			clearstatcache();
		}
	}

	private function set_restore_pair_state( $index, $state ) {
		$this->restore_txn['pairs'][ $index ]['state'] = $state;
		$this->write_restore_journal();
	}

	/**
	 * @param string      $live Live path.
	 * @param string|null $new  Staged replacement; none = the live entry is removed.
	 */
	private function add_restore_pair( $live, $new = null ) {
		$this->assert_live_path_in_app( $live );
		$this->restore_txn['pairs'][] = [
			'live'  => $live,
			'new'   => $new,
			'old'   => $this->restore_txn['stage'] . '/old/' . count( $this->restore_txn['pairs'] ),
			'state' => 'pending',
		];
	}

	private function commit_restore_transaction() {
		$stage = $this->restore_txn['stage'];

		// Marked first: a kill during the cleanup below must not roll back a finished restore.
		$this->restore_txn['committed'] = true;
		$this->write_restore_journal();
		$this->restore_txn = null;
		// The previous files go first: a kill in the middle must not leave them without the (committed) journal.
		if ( ! $this->remove_paths( [ $stage . '/old', $stage . '/new' ] ) ) {
			EE::warning( sprintf( 'Could not remove the previous site files in %s.', $stage ) );

			return;
		}
		$this->remove_scratch_dir();
		if ( ! $this->remove_restore_state( $stage ) ) {
			EE::warning( sprintf( 'Could not remove %s.', $stage ) );
		}
	}

	/**
	 * Undo a restore in reverse order: custom compose files, config, files, then DB. Best effort; keeps the stage when anything fails.
	 *
	 * @return bool
	 */
	private function rollback_restore_transaction() {
		$txn        = $this->restore_txn;
		$ok         = true;
		$config_dir = EE_ROOT_DIR . '/sites/' . $this->site_data['site_url'] . '/config';

		$this->sid_settings_notice = null;

		// First: the php config and DB steps below reach the containers through these files.
		if ( ! empty( $txn['compose'] ) ) {
			$ok = $this->rollback_custom_compose() && $ok;
		}
		if ( ! empty( $txn['conf'] ) ) {
			$saved = $txn['stage'] . '/config-before/nginx';
			// No links: EE puts none in the nginx config, and root would follow them there later.
			$rsync = sprintf( 'rsync -a --no-links --ignore-times --delete %s/ %s/', escapeshellarg( $saved ), escapeshellarg( $config_dir . '/nginx' ) );
			if ( is_dir( $saved ) && ! EE::exec( $rsync ) ) {
				EE::warning( 'Could not put back the nginx configuration.' );
				$ok = false;
			}
		}
		// Never by a copy from the host: the php container can swap anything in its config volume.
		if ( ! empty( $txn['php_conf'] ) ) {
			$ok = $this->rollback_php_conf( $txn['stage'] ) && $ok;
		}

		for ( $i = count( $txn['pairs'] ) - 1; $i >= 0; $i-- ) {
			$pair = $txn['pairs'][ $i ];
			if ( 'in' !== $pair['state'] && ! $this->path_exists( $pair['old'] ) ) {
				continue;
			}
			// Nothing saved, and what was put in went with its directory (a release dir removed since): nothing to undo.
			if ( ! $this->path_exists( $pair['old'] ) && ! $this->path_exists( dirname( $pair['live'] ) ) ) {
				continue;
			}
			$undone = $this->in_live_dir(
				$pair['live'],
				function ( $name ) use ( $i, $pair, $txn ) {
					$undone = true;
					if ( 'in' === $pair['state'] && $this->path_exists( $name ) && null !== $pair['new'] && ! $this->path_exists( $pair['new'] ) ) {
						$this->fs->mkdir( dirname( $pair['new'] ) );
						$undone = $this->rename_quietly( $name, $pair['new'] );
					}
					if ( $this->path_exists( $pair['old'] ) ) {
						// Something (a running request) recreated the live path between the two renames: move it aside.
						if ( $this->path_exists( $name ) ) {
							$this->rename_quietly( $name, $txn['stage'] . '/displaced-' . $i );
						}
						$undone = ! $this->path_exists( $name ) && $this->rename_quietly( $pair['old'], $name ) && $undone;
					}

					return $undone;
				}
			);
			// Never through a directory that now leads outside the site: kept in the stage, which then stays.
			if ( null === $undone ) {
				EE::warning( sprintf( 'Did not put back %s: %s is missing or leads outside the site.', $pair['live'], dirname( $pair['live'] ) ) );
			}
			$ok = true === $undone && $ok;
		}

		if ( 'importing' === $txn['db'] ) {
			$scratch = $this->prepare_scratch_dir();
			$result  = null;
			$saved  = $txn['stage'] . '/db-before.sql';
			$view   = $scratch . '/db-before.sql';
			// Older versions left the dump only in the scratch dir, where the site can put a link instead.
			if ( ! $this->path_exists( $saved ) && is_file( $view ) && ! is_link( $view ) ) {
				$this->rename_quietly( $view, $saved );
			}
			if ( $this->path_exists( $view ) ) {
				unlink( $view );
			}
			// Read-only for the container; a kill during the import still leaves the copy in the stage. The mode is set
			// on the stage's own file (same inode), never through the path the site user can replace.
			$dump_ok = is_file( $saved ) && ! is_link( $saved ) && chmod( $saved, 0644 );
			$copy    = function ( $handle ) use ( $saved ) {
				$in = fopen( $saved, 'r' );

				return false !== $in && false !== stream_copy_to_stream( $in, $handle ) && fclose( $in );
			};
			if ( $dump_ok && ( @link( $saved, $view ) || $this->place_file( $view, 0644, $copy ) ) ) { // phpcs:ignore Generic.PHP.NoSilencedErrors.Discouraged -- falls back to a copy.
				// Checked again here: no EE::error() may run in a shutdown handler.
				if ( ! preg_match( self::SHELL_SAFE_DB_NAME, (string) $this->site_data['db_name'] ) ) {
					throw new \RuntimeException( 'The database name is not supported for restore.' );
				}
				$reset   = $this->write_scratch_file( 'db-reset.sql', self::DB_RESET_SQL );
				$command = sprintf( 'mysql --defaults-extra-file=%1$s --skip-ssl %2$s < /var/www/%3$s/db-reset.sql 2>&1 && mysql --defaults-extra-file=%1$s --loose-skip-print-query-on-error --skip-ssl %2$s < /var/www/%3$s/db-before.sql 2>&1', $this->write_mysql_defaults_file(), $this->site_data['db_name'], self::RESTORE_STAGE_DIR );
				$result  = $this->launch_ee_shell( $command );
				$this->remove_mysql_defaults_files();
				foreach ( [ $view, $reset ] as $file ) {
					if ( $this->path_exists( $file ) ) {
						unlink( $file );
					}
				}
			}
			if ( null === $result || $result->return_code ) {
				EE::warning( 'Could not put back the previous database. ' . ( $result ? trim( $result->stdout . ' ' . $result->stderr ) : '' ) );
				$ok = false;
			}
		}

		if ( $ok ) {
			// Before the journal goes: a kill in between leaves it to retry. Kept on a failed rollback, as php.ini may still be the stripped one.
			$this->remove_sid_settings_copy( $txn );
			$this->restore_txn = null;
			$this->remove_scratch_dir();
			$journal = $this->get_restore_journal_file();
			// The journal first: a rollback replayed over a half-removed stage could move the put-back files away.
			if ( ! $this->remove_paths( [ $journal, $txn['stage'], $this->get_compose_snapshot_dir() ] ) ) {
				EE::warning( sprintf( 'The site was rolled back, but %s or %s could not be removed.', $journal, $txn['stage'] ) );
			}
		}

		return $ok;
	}

	/**
	 * Remove the copy of the backup's php.ini that drop_deprecated_session_sid_settings() saved for a restore that was rolled back.
	 *
	 * @param array $txn Restore transaction.
	 */
	private function remove_sid_settings_copy( array $txn ) {
		$file = $txn['sid_copy'] ?? null;
		// The journal is read back from disk: only the exact path the restore writes.
		$shape = '#^' . preg_quote( EE_BACKUP_DIR . '/', '#' ) . 'session-sid-settings-[0-9]+-[0-9]+-restore-[0-9]+/' . preg_quote( (string) $this->site_data['site_url'], '#' ) . '/php\.ini\z#';
		if ( ! is_string( $file ) || false !== strpos( $file, '..' ) || ! preg_match( $shape, $file ) ) {
			return;
		}

		$site_dir = dirname( $file );
		$root     = dirname( $site_dir );
		clearstatcache( true );
		if ( is_link( $root ) || is_link( $site_dir ) || is_link( $file ) ) {
			return;
		}
		// The rollback itself is done, so a copy that can't be removed is reported instead of keeping the journal for a retry.
		if ( is_file( $file ) && ! @unlink( $file ) ) { // phpcs:ignore Generic.PHP.NoSilencedErrors.Discouraged -- reported below.
			EE::warning( sprintf( 'Could not remove %s, the php.ini copy saved by the restore that was rolled back; remove it by hand.', $file ) );

			return;
		}
		// rmdir() refuses a dir that holds other sites' copies.
		@rmdir( $site_dir ); // phpcs:ignore Generic.PHP.NoSilencedErrors.Discouraged -- best effort.
		@rmdir( $root ); // phpcs:ignore Generic.PHP.NoSilencedErrors.Discouraged -- best effort.
	}

	/**
	 * Shutdown handler: a restore that exits before its commit is rolled back while the site lock is still held.
	 */
	public function rollback_restore_on_shutdown() {
		$this->in_shutdown = true;
		// An exit may have left the process anywhere, also in the site's directory, where child ee processes would read its ee.yml.
		chdir( EE_ROOT_DIR );
		try {
			$this->rollback_unfinished_restore();
		} catch ( \Throwable $e ) {
			// An exception here would also skip the shutdown handlers registered after this one.
			$where = null === $this->restore_txn ? '' : sprintf( ' %s; the next `ee site restore` retries the rollback.', $this->describe_rollback_leftovers( $this->restore_txn ) );
			EE::warning( 'The rollback stopped: ' . $e->getMessage() . $where );
		}
		$this->in_shutdown = false;
	}

	private function rollback_unfinished_restore() {
		// A failed restore must not leave its download behind to be taken for another backup next time.
		if ( $this->restore_in_progress ) {
			$this->clear_download_dir();
		}

		if ( null === $this->restore_txn ) {
			return;
		}

		if ( ! $this->restore_has_changes( $this->restore_txn ) ) {
			$this->remove_scratch_dir();
			$this->remove_paths( [ $this->get_restore_journal_file(), $this->restore_txn['stage'] ] );
			$this->restore_txn = null;
			EE::log( 'The site was not changed.' );

			return;
		}

		$txn = $this->restore_txn;
		EE::warning( 'The restore did not complete. Rolling the site back.' );
		if ( $this->rollback_restore_transaction() ) {
			// The DB is put back only when the import had started; before that it was never changed.
			EE::log( 'Rolled back: the site files and configuration are as they were before the restore' . ( 'importing' === $txn['db'] ? ', and the database was re-imported from the copy taken before it.' : '.' ) );
		} else {
			EE::warning( sprintf( 'The rollback did not complete. %s; the next `ee site restore` retries the rollback.', $this->describe_rollback_leftovers( $txn ) ) );
		}
	}

	/**
	 * @param array $txn Restore transaction.
	 *
	 * @return string Where an unfinished rollback left the previous site files, configuration and DB.
	 */
	private function describe_rollback_leftovers( array $txn ) {
		// Describe what is on disk now: the swap may not have started, and the dump may be gone.
		$parts = [];
		if ( ! empty( $this->list_dir( $txn['stage'] . '/old' ) ) ) {
			$parts[] = sprintf( 'the previous site files still staged are in %s/old', $txn['stage'] );
		}
		if ( ( ! empty( $txn['conf'] ) || ! empty( $txn['php_conf'] ) ) && is_dir( $txn['stage'] . '/config-before' ) ) {
			$parts[] = sprintf( 'the previous site configuration is saved in %s/config-before', $txn['stage'] );
		}
		// Not in the stage, see get_compose_snapshot_dir().
		if ( ! empty( $txn['compose'] ) && is_dir( $this->get_compose_snapshot_dir() ) ) {
			$parts[] = sprintf( 'the previous custom docker-compose files are saved in %s', $this->get_compose_snapshot_dir() );
		}
		if ( 'importing' === $txn['db'] ) {
			$parts[] = is_file( $txn['stage'] . '/db-before.sql' )
				? sprintf( 'the previous database is in %s/db-before.sql', $txn['stage'] )
				: 'the copy of the previous database is missing';
		} elseif ( 'saved' === $txn['db'] && is_file( $txn['stage'] . '/db-before.sql' ) ) {
			$parts[] = sprintf( 'the database was not changed (a copy taken before the restore is in %s/db-before.sql)', $txn['stage'] );
		}
		if ( empty( $parts ) ) {
			return sprintf( 'The rollback state is kept in %s', $txn['stage'] );
		}
		$last = array_pop( $parts );

		return ucfirst( empty( $parts ) ? $last : implode( ', ', $parts ) . ' and ' . $last );
	}

	/**
	 * @param string $file Journal file.
	 *
	 * @return array|null The journal, or null when it is missing or not one a rollback can use.
	 */
	private function read_restore_journal( $file ) {
		$journal = is_file( $file ) ? json_decode( (string) file_get_contents( $file ), true ) : null;
		$shape_ok = is_array( $journal ) && is_string( $journal['stage'] ?? null ) && is_array( $journal['pairs'] ?? null );
		// The rollback walks the pairs by index.
		$types_ok = $shape_ok && is_string( $journal['db'] ?? null ) && is_bool( $journal['committed'] ?? false );
		if ( ! $types_ok || array_values( $journal['pairs'] ) !== $journal['pairs'] ) {
			return null;
		}
		foreach ( $journal['pairs'] as $pair ) {
			$paths_ok = is_array( $pair ) && is_string( $pair['live'] ?? null ) && is_string( $pair['old'] ?? null ) && is_string( $pair['state'] ?? null );
			if ( ! $paths_ok || ! array_key_exists( 'new', $pair ) || ! ( null === $pair['new'] || is_string( $pair['new'] ) ) ) {
				return null;
			}
		}

		return $journal;
	}

	/**
	 * Roll back a restore that was killed before it finished (its journal is left in EE_BACKUP_DIR).
	 */
	private function recover_interrupted_restore() {
		$this->refuse_stage_inside_site();
		$journal_file = $this->get_restore_journal_file();
		$journal      = $this->read_unfinished_restore_journal();
		$stage        = $this->get_restore_stage_dir();

		// Written when the stage was inside app/ (an older version, or before the disk moved): never rolled back from there.
		if ( null !== $journal && $this->is_stage_in_site( $journal['stage'] ) ) {
			$message = 'An earlier restore of this site did not finish, and its files are in %s, inside the site, where its own code can'
				. ' change them, so EE does not roll it back. Check the site against %s and that directory, remove both and run the restore again.';
			EE::error( sprintf( $message, $journal['stage'], $journal_file ) );
		}

		// An unreadable journal counts as none, so what a rollback would need (previous files, database, config) is kept.
		$trusted  = array_filter( array_map( [ $this, 'read_restore_journal' ], $this->get_trusted_restore_journal_files() ) );
		$previous = array_filter(
			[
				'old/'           => ! empty( $this->list_dir( $stage . '/old' ) ),
				'db-before.sql'  => $this->path_exists( $stage . '/db-before.sql' ),
				'config-before/' => $this->path_exists( $stage . '/config-before' ),
			]
		);
		if ( null === $journal && empty( $trusted ) && ! empty( $previous ) ) {
			$message = 'An earlier restore left the previous site files, database or config (%1$s) in %2$s without a journal.'
				. ' Check them, put back what is missing, remove %2$s and run the restore again.';
			EE::error( sprintf( $message, implode( ', ', array_keys( $previous ) ), $stage ) );
		}

		if ( null !== $journal ) {
			EE::warning( 'An earlier restore of this site did not finish. Rolling it back first.' );
			$this->restore_txn = $journal;
			if ( ! $this->rollback_restore_transaction() ) {
				$this->restore_txn = null;
				EE::error( sprintf( 'Could not roll back the earlier restore; its files are in %s. Fix the problem above and run the restore again.', $journal['stage'] ) );
			}
			EE::log( 'The earlier restore was rolled back.' );
		}

		$this->remove_scratch_dir();
		$this->remove_restore_state( $stage );
	}

	/**
	 * Refuse a restore that would stage inside app/: the site's code can swap that stage, and the restore and its rollback
	 * would then move, read and chmod the site's files and links as root.
	 */
	private function refuse_stage_inside_site() {
		$stage = $this->get_restore_stage_dir();
		if ( ! $this->is_stage_in_site( $stage ) ) {
			return;
		}
		$app      = $this->get_site_app_dir();
		$app_real = realpath( $app );
		if ( false === $app_real ) {
			EE::error( sprintf( '%s is missing, so there is nothing to restore into. The site was not changed.', $app ) );
		}
		$journal = $this->get_restore_journal_file();
		$message = '%1$s (%2$s) is a mount point of its own, or %3$s is not writable, so a restore would stage the site\'s files inside'
			. ' the site, where its own code can change them before EE uses them as root. Put %2$s and %3$s on one filesystem (mount the'
			. ' disk on %3$s instead of on %2$s), or restore the site by hand. The site was not changed.';
		// The files of an earlier restore are where its journal says, which may not be today's stage.
		$left = $this->read_restore_journal( $journal )['stage'] ?? $stage;
		if ( $this->path_exists( $journal ) || $this->path_exists( $left ) ) {
			$message .= ' An earlier restore left %4$s and %5$s: check the site against them before you remove them.';
		}
		EE::error( sprintf( $message, $app, $app_real, dirname( $app_real ), $journal, $left ) );
	}

	/**
	 * A backup of a site left half-restored would replace good backups through retention.
	 */
	private function ensure_no_interrupted_restore() {
		if ( null !== $this->read_unfinished_restore_journal() ) {
			$this->capture_error( 'An interrupted restore left the site in an inconsistent state', self::ERROR_TYPE_VALIDATION, 1004 );
			$this->release_site_lock();
			$message = 'An earlier restore of %1$s did not finish, so the site may be half restored. Run `ee site restore %1$s` (optionally'
				. ' with --id=<backup-id>): it rolls the earlier restore back first and then restores that backup (by default this host\'s'
				. ' newest); if it refuses, follow its message. Then back up again.';
			EE::error( sprintf( $message, $this->site_data['site_url'] ) );
		}
	}

	private function restore_has_changes( $txn ) {
		if ( ! empty( $txn['conf'] ) || ! empty( $txn['php_conf'] ) || ! empty( $txn['compose'] ) || 'importing' === $txn['db'] ) {
			return true;
		}
		foreach ( $txn['pairs'] as $pair ) {
			if ( 'pending' !== $pair['state'] ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Create the site's public dir (0755) inside app/, never through a symlink the site put on the way.
	 */
	private function prepare_public_dir() {
		$public = $this->site_data['site_fs_path'] . '/app/' . str_replace( '/var/www/', '', $this->site_data['site_container_fs_path'] );
		// Run inside the dir itself: '.' can't be a symlink swapped in.
		$made = $this->in_live_dir(
			$public . '/.',
			function ( $here ) {
				return chmod( $here, 0755 );
			},
			true
		);
		if ( null === $made ) {
			EE::error( sprintf( '%s is not a directory inside the site (a symlink to another directory?). The site was not changed.', $public ) );
		}
		if ( ! $made ) {
			EE::error( sprintf( 'Could not set the mode of %s to 0755.', $public ) );
		}
	}

	private function ensure_wp_cli_yml() {
		$container_fs_path = rtrim( str_replace( '/var/www/', '', $this->site_data['site_container_fs_path'] ), '/' );
		$wp_cli_yml_path   = ltrim( str_replace( 'htdocs', '', $container_fs_path ), '/' );

		if ( empty( $wp_cli_yml_path ) ) {
			return;
		}
		$file    = $this->site_data['site_fs_path'] . '/app/htdocs/wp-cli.yml';
		$written = $this->in_live_dir(
			$file,
			function ( $name ) use ( $wp_cli_yml_path ) {
				// A file that sets the path (e.g. restored from the backup, maybe with more settings) is kept.
				if ( $this->wp_cli_yml_sets_path( $name ) ) {
					return true;
				}

				$placed = $this->place_file(
					$name,
					0644,
					function ( $handle ) use ( $wp_cli_yml_path ) {
						$line = "path: $wp_cli_yml_path/";

						return strlen( $line ) === fwrite( $handle, $line );
					}
				);

				return null === $placed ? 'mount' : $placed;
			},
			true
		);
		if ( 'mount' === $written ) {
			EE::error( sprintf( '%s is on a mount of its own inside the site. Unmount it before a restore. The site was not changed.', dirname( $file ) ) );
		}
		if ( null === $written ) {
			$this->fail( sprintf( '%s is not a directory inside the site (a symlink to another directory?), so the restore stopped.', dirname( $file ) ) );
		}
		if ( ! $written ) {
			$this->fail( sprintf( 'Could not write %s.', $file ) );
		}
	}

	/**
	 * Whether the site's wp-cli.yml sets a path, read only from the regular file lstat() saw (the site can swap the entry for
	 * a link or a FIFO in between) and only its first 64 KiB.
	 */
	private function wp_cli_yml_sets_path( $name ) {
		$seen = @lstat( $name ); // phpcs:ignore Generic.PHP.NoSilencedErrors.Discouraged -- false is the answer.
		if ( false === $seen || 0100000 !== ( $seen['mode'] & 0170000 ) ) {
			return false;
		}
		// 'n' opens with O_NONBLOCK, so a FIFO swapped in can't block the restore.
		$handle = @fopen( $name, 'rn' ); // phpcs:ignore Generic.PHP.NoSilencedErrors.Discouraged -- false is the answer.
		if ( false === $handle ) {
			return false;
		}
		$opened = fstat( $handle );
		$same   = false !== $opened && $opened['dev'] === $seen['dev'] && $opened['ino'] === $seen['ino'];
		$text   = $same ? (string) stream_get_contents( $handle, 65536 ) : '';
		fclose( $handle );

		return 1 === preg_match( '/^path:/m', $text );
	}

	private function exec_or_fail( $command, $error_message ) {
		if ( ! EE::exec( $command ) ) {
			EE::error( $error_message );
		}
	}

	/**
	 * Put a new file at $target in a site-writable dir: written next to app/ (root's, same filesystem), then renamed in.
	 * Never opened there: fopen() re-resolves the path string and its 'x' follows a dangling link; rename() follows none.
	 *
	 * @param string   $target Path of the new file (relative to the cwd, or a pinned path).
	 * @param int      $mode   Mode of the new file.
	 * @param callable $write  Gets the open handle; returns false on failure.
	 *
	 * @return bool|null Null when $target is on another mount than app/'s directory, so nothing was tried.
	 */
	private function place_file( $target, $mode, callable $write ) {
		$app_real = realpath( $this->get_site_app_dir() );
		$dir      = false === $app_real ? '' : dirname( $app_real );
		$here     = realpath( dirname( $target ) );
		// Across mounts rename() falls back to a copy, which opens $target by path; a bind mount keeps the device number.
		if ( '' === $dir || false === $here || stat( $dir )['dev'] !== stat( $here )['dev'] ) {
			return null;
		}
		foreach ( $this->get_mount_points() as $point ) {
			if ( $point === $app_real || ( 0 === strpos( $point, $app_real . '/' ) && 0 === strpos( $here . '/', $point . '/' ) ) ) {
				return null;
			}
		}
		$tmp    = $dir . '/.ee-new-' . bin2hex( random_bytes( 8 ) );
		$umask  = umask( 0777 & ~$mode );
		$handle = @fopen( $tmp, 'x' ); // phpcs:ignore Generic.PHP.NoSilencedErrors.Discouraged -- reported by the caller.
		umask( $umask );
		$ok = false !== $handle && false !== $write( $handle );
		$ok = false !== $handle && fclose( $handle ) && $ok && $this->rename_quietly( $tmp, $target );
		if ( ! $ok && $this->path_exists( $tmp ) ) {
			unlink( $tmp );
		}

		return $ok;
	}

	/**
	 * copy() to a new file in a root-owned place ('x' refuses an existing file, but not a dangling symlink).
	 *
	 * @param string $from Source.
	 * @param string $to   New file.
	 *
	 * @return bool
	 */
	private function copy_to_new_file( $from, $to ) {
		$in = @fopen( $from, 'r' ); // phpcs:ignore Generic.PHP.NoSilencedErrors.Discouraged -- callers report the failure.
		if ( false === $in ) {
			return false;
		}
		$out = @fopen( $to, 'x' ); // phpcs:ignore Generic.PHP.NoSilencedErrors.Discouraged -- callers report the failure.
		$ok  = false !== $out && false !== stream_copy_to_stream( $in, $out );
		fclose( $in );

		return false !== $out && fclose( $out ) && $ok;
	}

	/**
	 * rm -rf: it never follows a symlink, not even one the site swaps into a moved-aside directory while it runs, where
	 * Symfony's remove() checks a path and then descends through it.
	 *
	 * @param string[] $paths Paths.
	 *
	 * @return bool
	 */
	private function remove_paths( array $paths ) {
		return EE::exec( 'rm -rf -- ' . implode( ' ', array_map( 'escapeshellarg', $paths ) ) );
	}

	/**
	 * After a commit, or with nothing to roll back: the stage goes first, so a kill in between can't leave an uncommitted
	 * stage copy of the journal without the committed one in EE_BACKUP_DIR.
	 */
	private function remove_restore_state( $stage ) {
		return $this->remove_paths( [ $stage, $this->get_compose_snapshot_dir() ] ) && $this->remove_paths( [ $this->get_restore_journal_file() ] );
	}

	private function rename_or_fail( $from, $to ) {
		if ( ! $this->rename_quietly( $from, $to ) ) {
			EE::error( sprintf( 'Failed to move %s to %s.', $from, $to ) );
		}
	}

	private function rename_quietly( $from, $to ) {
		$renamed = @rename( $from, $to ); // phpcs:ignore Generic.PHP.NoSilencedErrors.Discouraged -- callers report the failure.
		clearstatcache();

		return $renamed;
	}

	private function path_exists( $path ) {
		return file_exists( $path ) || is_link( $path );
	}

	/**
	 * @param string $dir Directory.
	 *
	 * @return string[] Entry names, dotfiles included.
	 */
	private function list_dir( $dir ) {
		$entries = is_dir( $dir ) ? scandir( $dir ) : false;

		return false === $entries ? [] : array_values( array_diff( $entries, [ '.', '..' ] ) );
	}

	/**
	 * Verify an official rclone is installed (installing it if needed) and the configured backend exists.
	 * Read-only paths such as `ee site backup --list` run it too, before their first rclone call.
	 */
	private function check_rclone_available() {
		$this->ensure_official_rclone();

		$command = 'rclone listremotes';
		$output  = EE::launch( $command );

		$rclone_path    = get_config_value( 'rclone-path', 'easyengine:easyengine' );
		$rclone_backend = explode( ':', $rclone_path )[0];
		$rclone_path    = $rclone_backend . ':';

		// Exact match: `myeasyengine:` must not satisfy `easyengine:` (BKP-12). On-the-fly remotes (":s3,…:bucket") have no name to check.
		if ( '' !== $rclone_backend && ! in_array( $rclone_path, array_map( 'trim', explode( "\n", $output->stdout ) ), true ) ) {
			$this->capture_error(
				sprintf( 'rclone backend "%s" is not configured. Please create it using `rclone config`', $rclone_backend ),
				self::ERROR_TYPE_CONFIG,
				2002
			);
			EE::error( sprintf( 'rclone backend "%s" does not exist. Please create it using `rclone config`', $rclone_backend ) );
		}
	}

	/**
	 * Replace a missing, too old or distro-packaged rclone with the official stable build.
	 */
	private function ensure_official_rclone() {
		if ( IS_DARWIN || '0' !== trim( EE::launch( 'id -u' )->stdout ) ) {
			$found = $this->inspect_rclone();
			if ( '' !== $found['problem'] ) {
				$this->rclone_install_failed( $found, 'EasyEngine installs it automatically only when run as root on Linux.' );
			}
			return;
		}

		// Cron backups of several sites can start together: an rclone seen mid-install could pass or be removed twice.
		$this->fs->mkdir( EE_BACKUP_DIR );
		$lock_file = EE_BACKUP_DIR . '/rclone-install.lock';
		$lock      = @fopen( $lock_file, 'c' ); // phpcs:ignore Generic.PHP.NoSilencedErrors.Discouraged -- reported below.
		if ( ! $lock || ! flock( $lock, LOCK_EX ) ) {
			$this->rclone_config_failed( sprintf( 'Could not lock %s to check rclone.', $lock_file ) );
		}
		$found = $this->inspect_rclone();
		if ( '' !== $found['problem'] ) {
			$this->install_official_rclone( $found );
		}
		flock( $lock, LOCK_UN );
		fclose( $lock );
	}

	/**
	 * The rclone at $bin (PATH lookup for a bare name): path, `rclone version` string, owning package manager, and
	 * why EE won't use it ('' when it is an official stable build at RCLONE_MIN_VERSION or newer).
	 *
	 * @param string $bin
	 *
	 * @return array
	 */
	private function inspect_rclone( $bin = 'rclone' ) {
		$path = trim( EE::launch( 'command -v ' . escapeshellarg( $bin ) )->stdout );
		if ( '' === $path ) {
			return [
				'path'    => '',
				'version' => '',
				'owner'   => '',
				'problem' => 'is not installed',
			];
		}

		$first_line = strtok( EE::launch( escapeshellarg( $path ) . ' version' )->stdout, "\n" );
		$version    = preg_match( '/^rclone (v\S+)/', (string) $first_line, $m ) ? $m[1] : '';
		$owner      = $this->rclone_package_owner( $path );

		if ( ! preg_match( '/^v(\d+\.\d+\.\d+)/', $version, $m ) ) {
			$problem = 'reports no version';
		} elseif ( '-DEV' === substr( $version, -4 ) ) {
			$problem = sprintf( '%s is a distro build', $version );
		} elseif ( '' !== $owner ) {
			$problem = sprintf( '%s is installed by %s', $version, $owner );
		} elseif ( "v$m[1]" !== $version ) {
			$problem = sprintf( '%s is not a stable release', $version );
		} elseif ( version_compare( $m[1], self::RCLONE_MIN_VERSION, '<' ) ) {
			$problem = sprintf( '%s is older than v%s', $version, self::RCLONE_MIN_VERSION );
		} else {
			$problem = '';
		}

		return compact( 'path', 'version', 'owner', 'problem' );
	}

	/**
	 * @param string $path
	 *
	 * @return string 'dpkg', 'rpm', 'snap' or '' for a binary no package manager owns.
	 */
	private function rclone_package_owner( $path ) {
		if ( 0 === strpos( $path, '/snap/' ) ) {
			return 'snap';
		}
		$real = escapeshellarg( realpath( $path ) ?: $path );
		if ( EE::exec( "dpkg -S $real" ) ) {
			return 'dpkg';
		}

		return EE::exec( "rpm -qf $real" ) ? 'rpm' : '';
	}

	/**
	 * Remove a distro rclone and run the official installer, then confirm the rclone first in PATH is usable.
	 *
	 * @param array $found inspect_rclone() result for the current rclone.
	 */
	private function install_official_rclone( array $found ) {
		$old      = '' === $found['path'] ? '' : $this->rclone_config_file( $found['path'] );
		$target   = $this->rclone_config_target( $found, $old );
		$expected = '' !== $target ? $target : $old;
		$this->check_no_config_beside_official_rclone( $found, $old );

		// Fetch the script before removing anything, so a host that can't reach rclone.org keeps the rclone it has.
		$script = tempnam( sys_get_temp_dir(), 'ee-rclone-install' );
		$fetch  = EE::launch( sprintf( 'curl -fsSL --max-time 60 %s -o %s', self::RCLONE_INSTALLER, escapeshellarg( $script ) ) );
		if ( $fetch->return_code ) {
			unlink( $script );
			$this->rclone_install_failed( $found, sprintf( 'Could not download the installer (%s).', trim( $fetch->stderr ) ) );
		}

		// install.sh skips the download when `rclone --version` in PATH reports the current release, as a snap usually
		// does; an empty stub first in PATH makes it always install. Root-only dir: everything in it runs as root.
		$stub  = EE_BACKUP_DIR . '/.rclone-stub';
		$write = sprintf( 'mkdir -p -m 0700 %1$s && printf "#!/bin/sh\n" > %1$s/rclone && chmod 0755 %1$s/rclone', escapeshellarg( $stub ) );
		if ( EE::launch( $write )->return_code ) {
			unlink( $script );
			$this->rclone_install_failed( $found, sprintf( 'Could not write %s/rclone.', $stub ) );
		}

		// install.sh unpacks the release zip with unzip.
		$this->check_and_install( 'unzip', 'unzip' );

		// install.sh overwrites /usr/bin/rclone, which a package may own even when another rclone comes first in PATH.
		$packaged = in_array( $found['owner'], [ 'dpkg', 'rpm' ], true ) ? $found : $this->inspect_rclone( self::RCLONE_OFFICIAL_PATH );
		// The release is downloaded only after the package is gone; keep a copy to put back if that fails.
		$copy = '';
		if ( '' !== $packaged['owner'] ) {
			$copy = tempnam( sys_get_temp_dir(), 'ee-rclone-old' );
			if ( EE::launch( sprintf( 'cp -p %s %s', escapeshellarg( $packaged['path'] ), escapeshellarg( $copy ) ) )->return_code ) {
				unlink( $copy );
				unlink( $script );
				$this->rclone_install_failed( $found, sprintf( 'Could not keep a copy of %s.', $packaged['path'] ) );
			}
			if ( EE::launch( self::RCLONE_PACKAGE_REMOVE[ $packaged['owner'] ] )->return_code ) {
				unlink( $script );
				$this->restore_packaged_rclone( $packaged, $copy );
				$this->rclone_install_failed( $found, sprintf( 'Could not remove the %s rclone package.', $packaged['owner'] ) );
			}
		}

		// A snap owns no file install.sh writes, so it stays until the official build works.
		// Exit codes can't be trusted (3 means already up to date); the re-check below decides.
		$run     = sprintf( 'timeout -k 10 %d bash %s', self::RCLONE_INSTALL_TIMEOUT, escapeshellarg( $script ) );
		$install = EE::launch( sprintf( 'PATH=%s${PATH:+:$PATH} %s', escapeshellarg( $stub ), $run ) );
		$this->fs->remove( $stub );
		unlink( $script );
		$official_ok = '' === $this->inspect_rclone( self::RCLONE_OFFICIAL_PATH )['problem'];
		// With /usr/bin/rclone in place the copy is never put back.
		if ( $official_ok && '' !== $copy ) {
			unlink( $copy );
			$copy = '';
		}
		if ( $official_ok && 'snap' === $found['owner'] ) {
			$this->remove_snap_rclone( $found, $old, $target );
		} elseif ( $official_ok && '' !== $target ) {
			$this->move_rclone_config( $old, $target );
		}
		$after = $this->inspect_rclone();

		// An older unpackaged copy earlier in PATH (e.g. /usr/local/bin) still shadows the new official build.
		$shadowed = '' !== $after['problem'] && '' === $after['owner'] && self::RCLONE_OFFICIAL_PATH !== $after['path'];
		if ( $shadowed && $official_ok ) {
			EE::launch( 'rm -f ' . escapeshellarg( $after['path'] ) );
			$after = $this->inspect_rclone();
		}

		if ( '' !== $after['problem'] ) {
			$output = trim( $install->stderr ?: $install->stdout );
			if ( 124 === $install->return_code ) {
				$output = sprintf( 'the installer timed out after %d seconds', self::RCLONE_INSTALL_TIMEOUT );
			}
			$this->restore_packaged_rclone( $packaged, $copy );
			$this->rclone_install_failed( $found, sprintf( 'After the installer rclone %s (%s).', $after['problem'], $output ) );
		}
		if ( '' !== $copy ) {
			unlink( $copy );
		}

		// Same-named remotes in another file may point elsewhere, so only the same file keeps backups where they were.
		$new = $this->rclone_config_file( $after['path'] );
		if ( '' !== $old && $new !== $expected ) {
			$this->rclone_config_failed( sprintf(
				'rclone %1$s read %2$s, but the official rclone reads %3$s. Copy the remotes you need into %3$s, then re-run.',
				$found['version'],
				$expected,
				'' !== $new ? $new : 'no config file'
			) );
		}

		$was = '' === $found['path'] ? 'not installed' : $found['version'];
		EE::log( sprintf( 'Installed the official rclone %s (was %s).', $after['version'], $was ?: 'an unknown version' ) );
	}

	/**
	 * Remove a snap rclone once the official build works; its config is copied first, since `snap remove` deletes it.
	 *
	 * @param array  $found  inspect_rclone() result for the snap.
	 * @param string $old    Its config file.
	 * @param string $target Where the official rclone reads it; '' when nothing has to move.
	 */
	private function remove_snap_rclone( array $found, $old, $target ) {
		// Copied, not moved: a snap that can't be removed keeps working with its own config.
		if ( '' !== $target ) {
			$this->copy_rclone_config( $old, $target );
			EE::log( sprintf( 'Copied the rclone config %s to %s, where the official rclone reads it.', $old, $target ) );
		}
		if ( ! EE::launch( self::RCLONE_PACKAGE_REMOVE['snap'] )->return_code ) {
			return;
		}
		// Still first in PATH, the snap keeps its config; the copy would only block the re-run as an existing default.
		if ( 'snap' === $this->inspect_rclone()['owner'] ) {
			if ( '' !== $target ) {
				unlink( $target );
			}
			$this->rclone_install_failed( $found, 'Could not remove the snap rclone package.' );
		}
		EE::warning( 'Could not remove the snap rclone. Remove it with `snap remove rclone`.' );
	}

	/**
	 * Put the copy of a removed package's rclone back when nothing replaced it, so the host keeps a working rclone.
	 *
	 * @param array  $found inspect_rclone() result for the packaged rclone.
	 * @param string $copy  Its copy, or '' when none was kept.
	 */
	private function restore_packaged_rclone( array $found, $copy ) {
		if ( '' === $copy ) {
			return;
		}
		$missing = '' === $this->inspect_rclone( $found['path'] )['path'];
		if ( $missing && ! EE::launch( sprintf( 'cp -p %s %s', escapeshellarg( $copy ), escapeshellarg( $found['path'] ) ) )->return_code ) {
			EE::log( sprintf( 'Put rclone %s back at %s.', $found['version'], $found['path'] ) );
		}
		unlink( $copy );
	}

	/**
	 * @param string $path
	 *
	 * @return string The config file the rclone at $path reads; '' when it names none.
	 */
	private function rclone_config_file( $path ) {
		$lines = explode( "\n", trim( EE::launch( escapeshellarg( $path ) . ' config file' )->stdout ) );
		$file  = end( $lines );

		return '/' === substr( $file, 0, 1 ) ? $file : '';
	}

	/**
	 * Stop while nothing is changed when a config beside /usr/bin/rclone would be read instead of the one in use.
	 *
	 * @param array  $found inspect_rclone() result.
	 * @param string $old   Config file of the replaced rclone; '' when it names none.
	 */
	private function check_no_config_beside_official_rclone( array $found, $old ) {
		$beside = dirname( self::RCLONE_OFFICIAL_PATH ) . '/rclone.conf';
		if ( '' === $old || getenv( 'RCLONE_CONFIG' ) || $beside === $old || ! file_exists( $beside ) ) {
			return;
		}
		$this->rclone_config_failed( sprintf(
			'rclone %1$s reads %2$s, but the official rclone would read %3$s beside it instead. '
			. 'Move the remotes you need from %3$s into %2$s and delete %3$s, then re-run.',
			$found['version'],
			$old,
			$beside
		) );
	}

	/**
	 * Where the official build will look for a config the replaced rclone reads from beside its binary (portable mode)
	 * or from inside its snap, or '' when nothing has to move. Stops while nothing is changed when it can't move safely.
	 *
	 * @param array  $found inspect_rclone() result.
	 * @param string $old   rclone_config_file() of the replaced binary.
	 *
	 * @return string
	 */
	private function rclone_config_target( array $found, $old ) {
		// rclone looks beside its resolved executable, so a config beside /usr/bin/rclone stays in use.
		$dir      = dirname( realpath( $found['path'] ) ?: $found['path'] );
		$portable = "$dir/rclone.conf" === $old && dirname( self::RCLONE_OFFICIAL_PATH ) !== $dir;
		$snap     = 'snap' === $found['owner'] && is_file( $old );
		if ( ! $old || getenv( 'RCLONE_CONFIG' ) || ! ( $portable || $snap ) ) {
			return '';
		}

		$config_home = getenv( 'XDG_CONFIG_HOME' );
		if ( ! $config_home && getenv( 'HOME' ) ) {
			$config_home = getenv( 'HOME' ) . '/.config';
		}
		// Without HOME rclone falls back to the passwd home, which EE would have to guess.
		if ( ! $config_home ) {
			$this->rclone_config_failed( sprintf(
				'rclone %s reads %s, and HOME is not set to tell where the official rclone will look. Set HOME, then re-run.',
				$found['version'],
				$old
			) );
		}
		// rclone prints its config path cleaned, so a trailing '/' in HOME must not leave '//' to compare.
		$target = preg_replace( '#/+#', '/', $config_home . '/rclone/rclone.conf' );
		if ( $target === $old ) {
			return '';
		}
		if ( file_exists( $target ) ) {
			$this->rclone_config_failed( sprintf(
				'rclone %1$s reads %2$s, where the official rclone will not look, and %3$s exists. '
				. 'Merge the remotes of %2$s into %3$s, delete %2$s, then re-run.',
				$found['version'],
				$old,
				$target
			) );
		}
		// rclone expands it to the config's own directory, which changes with the move.
		if ( false !== strpos( file_get_contents( $old ), 'RCLONE_CONFIG_DIR' ) ) {
			$this->rclone_config_failed( sprintf(
				'rclone %1$s reads %2$s, which names files by RCLONE_CONFIG_DIR, and the official rclone will read it from %3$s. '
				. 'Replace RCLONE_CONFIG_DIR in %2$s with absolute paths, then re-run.',
				$found['version'],
				$old,
				$target
			) );
		}

		return $target;
	}

	/**
	 * @param string $from
	 * @param string $to Must not exist yet.
	 */
	private function move_rclone_config( $from, $to ) {
		$this->copy_rclone_config( $from, $to );
		unlink( $from );
		EE::log( sprintf( 'Moved the rclone config %s to %s, where the official rclone reads it.', $from, $to ) );
	}

	/**
	 * @param string $from
	 * @param string $to Must not exist yet.
	 */
	private function copy_rclone_config( $from, $to ) {
		$this->fs->mkdir( dirname( $to ) );
		chmod( dirname( $to ), 0700 );
		if ( ! $this->copy_to_new_file( $from, $to ) ) {
			$this->rclone_config_failed( sprintf( 'Could not move the rclone config %s to %s. Move it there, then re-run.', $from, $to ) );
		}
		chmod( $to, 0600 );
	}

	/**
	 * @param string $message
	 */
	private function rclone_config_failed( $message ) {
		$this->capture_error( $message, self::ERROR_TYPE_CONFIG, 2001 );
		EE::error( $message );
	}

	/**
	 * @param array  $found  inspect_rclone() result.
	 * @param string $reason Why the official build could not be installed.
	 */
	private function rclone_install_failed( array $found, $reason ) {
		$message = sprintf( 'rclone %s, and the official build could not be installed. %s', $found['problem'], $reason );
		$this->capture_error( $message, self::ERROR_TYPE_CONFIG, 2001 );
		EE::error( sprintf( '%s Install it with `%s` (remove a distro rclone package first), then re-run.', $message, self::RCLONE_INSTALL_CMD ) );
	}

	private function pre_backup_restore_checks() {
		$this->check_rclone_available();

		$this->check_and_install( 'zip', 'zip' );
		$this->check_and_install( '7z', 'p7zip-full' );
		$this->check_and_install( 'unzip', 'unzip' );
		$this->check_and_install( 'rsync', 'rsync' );


		if ( ! $this->fs->exists( EE_BACKUP_DIR ) ) {
			$this->fs->mkdir( EE_BACKUP_DIR );
		}


		$lock_file = EE_BACKUP_DIR . '/' . $this->site_data['site_url'] . '.lock';

		if ( $this->fs->exists( $lock_file ) ) {
			$this->capture_error(
				'Another backup/restore process is already running for this site',
				self::ERROR_TYPE_LOCK,
				2003
			);
			EE::error( sprintf( 'Another backup/restore process is running. Please wait for it to complete. If none is running (e.g. one was killed), remove %s.', $lock_file ) );
		} else {
			$this->fs->dumpFile( $lock_file, 'lock' );
			$this->site_lock_file = $lock_file;
			// A failed or refused run must not block the next one (and the next restore rolls back a half-finished one).
			register_shutdown_function( [ $this, 'release_site_lock' ] );
		}
	}

	/**
	 * Shutdown handler: remove the per-site lock file this process created.
	 */
	public function release_site_lock() {
		if ( null !== $this->site_lock_file && file_exists( $this->site_lock_file ) ) {
			unlink( $this->site_lock_file );
		}
		$this->site_lock_file = null;
	}

	private function pre_backup_check() {
		$this->pre_backup_restore_checks();

		// The archive holds all of app/, not only htdocs/.
		$site_path = $this->get_site_app_dir();
		$site_size = $this->dir_size( $site_path );

		EE::debug( 'Site size: ' . $site_size );

		if ( in_array( $this->site_data['site_type'], [ 'php', 'wp' ] ) && ! empty( $this->site_data['db_name'] ) ) {
			$site_size += $this->get_db_size();
			EE::debug( 'Site size with db: ' . $site_size );
		}

		$free_space = disk_free_space( EE_BACKUP_DIR );
		EE::debug( 'Free space: ' . $free_space );

		if ( $site_size > $free_space ) {
			$error_message = $this->build_disk_space_error_message( 'backup', $site_size, $free_space );

			$this->capture_error(
				sprintf(
					'Insufficient disk space for backup. Required: %s, Available: %s',
					$this->format_bytes( $site_size ),
					$this->format_bytes( $free_space )
				),
				self::ERROR_TYPE_DISK_SPACE,
				3001
			);

			$this->release_site_lock();
			EE::error( $error_message );
		}
	}

	/**
	 * Build a disk space error message for backup/restore operations.
	 *
	 * @param string $operation   The operation name ('backup' or 'restore').
	 * @param int $required_space The required disk space in bytes.
	 * @param int $free_space     The available free space in bytes.
	 *
	 * @return string The formatted error message.
	 */
	private function build_disk_space_error_message( $operation, $required_space, $free_space ) {
		$additional_space    = $required_space - $free_space;
		$required_formatted  = $this->format_bytes( $required_space );
		$available_formatted = $this->format_bytes( $free_space );
		$needed_formatted    = $this->format_bytes( $additional_space );

		return sprintf(
			"Not enough disk space to take %s.\n" .
			"Required: %s (%s bytes)\n" .
			"Available: %s (%s bytes)\n" .
			"Additional space needed: %s (%s bytes)\n" .
			"Please free up some space and try again.",
			$operation,
			$required_formatted,
			number_format( $required_space ),
			$available_formatted,
			number_format( $free_space ),
			$needed_formatted,
			number_format( $additional_space )
		);
	}

	private function check_and_install( $command, $name ) {
		$status = EE::exec( "command -v $command" );
		if ( ! $status ) {
			if ( IS_DARWIN ) {
				$this->capture_error(
					sprintf( '%s is not installed (required for backup/restore)', $name ),
					self::ERROR_TYPE_CONFIG,
					2010
				);
				EE::error( "$name is not installed. Please install $name for backup/restore. You can install it using `brew install $name`." );
			} else {
				$status = EE::exec( 'apt-get --version' );
				if ( $status ) {
					$apt = self::APT_GET;
					EE::exec( "$apt update < /dev/null" );
					EE::exec( "$apt install -y $name < /dev/null" );
					if ( ! EE::exec( "command -v $command" ) ) {
						$this->capture_error(
							sprintf( '%s is not installed and could not be installed with apt-get', $name ),
							self::ERROR_TYPE_CONFIG,
							2013
						);
						EE::error( "Failed to install $name with apt-get. Please install $name for backup/restore." );
					}
				} else {
					$this->capture_error(
						sprintf( '%s is not installed and could not be auto-installed (apt-get not available)', $name ),
						self::ERROR_TYPE_CONFIG,
						2011
					);
					EE::error( "$name is not installed. Please install $name for backup/restore." );
				}
			}
		}
	}

	/**
	 * Take the site directory's lock, which `ee site php-compat` holds while it scans app/, for the rest of the restore, which
	 * replaces app/; the lock goes with the process. Shared: php-compat holds it exclusive, so it can tell a restore from a check.
	 */
	private function hold_scan_lock() {
		$holders = 'A php-compat check or estimate, `ee site php-compat %1$s --cancel` or `ee site delete %1$s`';
		$why     = 'holds the site\'s lock (a check reads the files a restore replaces)';
		$next    = 'Wait for it to finish or stop it with `ee site php-compat %1$s --cancel`, then run the restore again.';
		$message = sprintf( "$holders $why. $next", $this->site_data['site_url'] );
		$handle  = @fopen( $this->site_data['site_fs_path'], 're' ); // phpcs:ignore Generic.PHP.NoSilencedErrors.Discouraged -- handled below.
		// A --cancel holds it only for a moment: try for a few seconds before refusing.
		$locked = false;
		for ( $try = 0; false !== $handle && $try < 30; $try++ ) {
			if ( $try ) {
				usleep( 100000 );
			}
			$locked = flock( $handle, LOCK_SH | LOCK_NB, $would_block );
			if ( $locked || ! $would_block ) {
				break;
			}
		}
		if ( $locked ) {
			$this->scan_lock = $handle;

			return;
		}
		if ( false !== $handle ) {
			fclose( $handle );
		}
		// Without the lock (held, or no flock here), the scanner's container still shows a running check.
		if ( ! empty( $would_block ) || 'running' === \EE_DOCKER::container_status( 'ee-php-compat-' . $this->site_data['site_url'] ) ) {
			EE::error( $message );
		}
	}

	private function pre_restore_check() {

		$this->pre_backup_restore_checks();
		// Only with the lock held: a restore refused by another run's lock must leave that run's download dir alone.
		$this->restore_in_progress = true;

		// A restore killed mid-way (SIGKILL, OOM) is rolled back before anything else.
		$this->recover_interrupted_restore();

		// Never reuse what a failed backup or restore left in the download dir: it may be another backup (BKP-1).
		$this->clear_download_dir();

		$remote_path = $this->get_remote_path( false );
		$command     = sprintf( 'rclone size --json %s', escapeshellarg( $remote_path ) );
		$output      = EE::launch( $command );

		if ( $output->return_code ) {
			EE::error( 'Failed to get remote backup size.' );
		}

		$remote_size = json_decode( $output->stdout, true )['bytes'];
		EE::debug( 'Remote backup size: ' . $remote_size );

		$free_space = disk_free_space( EE_BACKUP_DIR );
		if ( false === $free_space ) {
			EE::error( 'Unable to determine free disk space for backup directory.' );
		}

		if ( $remote_size > $free_space ) {
			$required_space      = $remote_size;
			$additional_space    = $required_space - $free_space;
			$required_formatted  = $this->format_bytes( $required_space );
			$available_formatted = $this->format_bytes( $free_space );
			$needed_formatted    = $this->format_bytes( $additional_space );

			$error_message = sprintf(
				"Not enough disk space to restore backup.\n" .
				"Required: %s (%s bytes)\n" .
				"Available: %s (%s bytes)\n" .
				"Additional space needed: %s (%s bytes)\n" .
				"Please free up some space and try again.",
				$required_formatted,
				number_format( $required_space ),
				$available_formatted,
				number_format( $free_space ),
				$needed_formatted,
				number_format( $additional_space )
			);

			EE::error( $error_message );
		}


		$backup_dir = EE_BACKUP_DIR . '/' . $this->site_data['site_url'];

		if ( ! $this->fs->exists( $backup_dir ) ) {
			$this->fs->mkdir( $backup_dir );
		}

		$backup_site_info = $backup_dir . '/metadata.json';

		if ( ! $this->fs->exists( $backup_site_info ) ) {
			$this->rclone_download( $backup_dir );
		}


		$backup_site_data = json_decode( file_get_contents( $backup_site_info ), true );

		// A missing/corrupt metadata.json (or one lacking the keys compared below)
		// would otherwise silently bypass the site-type / public-dir match checks.
		if ( ! is_array( $backup_site_data ) || ! isset( $backup_site_data['site_type'], $backup_site_data['site_container_fs_path'] ) ) {
			EE::error( 'Backup metadata is missing or corrupt. Cannot safely restore this backup.' );
		}

		$this->restore_metadata = $backup_site_data;

		if ( $this->site_data['site_type'] !== $backup_site_data['site_type'] ) {
			EE::error( 'Site type does not match with the backed up site.' );
		}


		if ( ( ! empty( $this->site_data['db_name'] ) && empty( $backup_site_data['db_name'] ) ) || ( empty( $this->site_data['db_name'] ) && ! empty( $backup_site_data['db_name'] ) ) ) {
			EE::error( 'Database mismatch between backup and current site.' );
		}


		if ( $this->site_data['site_container_fs_path'] !== $backup_site_data['site_container_fs_path'] ) {
			EE::error( 'Site public-dir does not match with the backed up site.' );
		}


		$this->prepare_public_dir();

		if ( 'wp' === $this->site_data['site_type'] ) {
			$this->ensure_wp_cli_yml();
		}

		$chown_command = sprintf( 'chown -R www-data:www-data %s/app/', $this->site_data['site_fs_path'] );
		EE::exec( $chown_command );
	}


	private function format_bytes( $bytes, $precision = 2 ) {
		$units = [ 'B', 'KB', 'MB', 'GB', 'TB' ];

		$bytes = max( $bytes, 0 );
		$pow   = floor( ( $bytes ? log( $bytes ) : 0 ) / log( 1024 ) );
		$pow   = min( $pow, count( $units ) - 1 );

		$size = $bytes / pow( 1024, $pow );

		return round( $size, $precision ) . ' ' . $units[ $pow ];
	}

	private function dir_size( string $directory ) {
		$size = 0;

		EE::debug( "Calculating size of $directory" );

		if ( ! $this->fs->exists( $directory ) ) {
			EE::error( "Directory does not exist: $directory" );
		}

		$files = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $directory, \FilesystemIterator::SKIP_DOTS ) );

		foreach ( $files as $file ) {
			if ( ! $file->isReadable() ) {
				continue;
			}
			$size += $file->getSize();
		}

		EE::debug( "Size of $directory: $size" );

		return $size;
	}


	private function get_db_size() {
		$query = "
			SELECT
				table_schema AS 'Database',
				SUM(data_length + index_length) AS 'Size (Bytes)'
			FROM
				information_schema.TABLES
			WHERE
				table_schema = '" . str_replace( [ '\\', "'" ], [ '\\\\', "''" ], $this->site_data['db_name'] ) . "'
			GROUP BY
				table_schema;
		";


		$query_file = EE_ROOT_DIR . '/sites/' . $this->site_data['site_url'] . '/app/htdocs/db_size_query.sql';
		$this->fs->dumpFile( $query_file, $query );


		// No credential in the command: it passes two shells on the host (BKP-15).
		$defaults_file = $this->write_mysql_defaults_file();
		$command       = sprintf( 'mysql --defaults-extra-file=%s --skip-ssl < /var/www/htdocs/db_size_query.sql', $defaults_file );

		$output = $this->launch_ee_shell( $command );


		$this->fs->remove( $query_file );
		$this->remove_mysql_defaults_files();


		$size        = 0;
		$size_output = explode( "\n", $output->stdout );

		if ( count( $size_output ) > 1 ) {
			$size_array = explode( "\t", $size_output[1] );
			$size       = isset( $size_array[1] ) ? $size_array[1] : 0;
		}

		EE::debug( "DB size: $size" );

		return (int) $size;
	}

	private function list_remote_backups() {

		// Listing is read-only: it doesn't create this host's id.
		$backups = $this->get_remote_backups( false );

		if ( null === $backups ) {
			EE::error( 'Error listing remote backups: ' . $this->rclone_error ); // Display specific error
		}

		// This host's backups first (restore picks the newest of them), then pre-host-id ones, then other hosts' as <host-id>/<id>.
		$all = array_merge( $backups['own'], $backups['legacy'], $backups['foreign'] );

		if ( ! empty( $backups['incomplete'] ) ) {
			EE::warning( sprintf( 'Not listed, incomplete (interrupted uploads): %s', implode( ', ', $backups['incomplete'] ) ) );
		}

		if ( empty( $all ) ) {
			EE::log( 'No remote backups found.' );

			return;
		}

		foreach ( $all as $backup ) {
			EE::log( $backup );
		}
	}

	/**
	 * Complete backups of this site on the remote, each list newest first; null when rclone failed.
	 *
	 * @return array{own:string[],legacy:string[],foreign:string[],incomplete:string[]}|null own: this host's ids, legacy: ids
	 *         directly under <rclone-path>/<site>/ (before BKP-8), foreign: <host-id>/<id> of other hosts, incomplete:
	 *         interrupted uploads of any of them, as their path below <rclone-path>/<site>/ (BKP-20).
	 */
	private function get_remote_backups( $create_host_id = true ) {
		$site_root = $this->get_rclone_config_path();
		$entries   = $this->list_remote_dirs( $site_root );

		if ( null === $entries ) {
			return null;
		}

		// The files of the old-layout backups; the filter keeps rclone out of the host dirs, one of which may be unreadable.
		$legacy_files = [];
		if ( ! empty( array_filter( $entries, [ $this, 'is_backup_id' ] ) ) ) {
			$legacy = $this->list_remote_tree( $site_root, '/*_????-??-??-??-??-??/*' );
			if ( null === $legacy ) {
				return null;
			}
			$legacy_files = $legacy['files'];
		}

		// null: this host has no id yet, so every host dir is another host's.
		$own     = $this->get_backup_host_id( $create_host_id );
		$backups = [
			'own'        => [],
			'legacy'     => [],
			'foreign'    => [],
			'incomplete' => [],
		];

		foreach ( $entries as $entry ) {
			if ( $this->is_backup_id( $entry ) ) {
				if ( $this->is_complete_backup( isset( $legacy_files[ $entry ] ) ? $legacy_files[ $entry ] : [], false ) ) {
					$backups['legacy'][] = $entry;
				} else {
					$backups['incomplete'][] = $entry;
				}
				continue;
			}
			if ( ! $this->is_valid_backup_host_id( $entry ) ) {
				continue;
			}

			$host = $this->list_remote_tree( $site_root . '/' . $entry );
			if ( null === $host ) {
				if ( $entry === $own ) {
					return null;
				}
				// Another host's dir we can't read must not block this host's own backups.
				EE::warning( sprintf( 'Could not list the backups of host %s: %s', $entry, $this->rclone_error ) );
				continue;
			}

			foreach ( array_filter( $host['dirs'], [ $this, 'is_backup_id' ] ) as $id ) {
				if ( ! $this->is_complete_backup( $host['files'][ $id ], true ) ) {
					$backups['incomplete'][] = $entry . '/' . $id;
				} elseif ( $entry === $own ) {
					$backups['own'][] = $id;
				} else {
					$backups['foreign'][] = $entry . '/' . $id;
				}
			}
		}

		rsort( $backups['own'] );
		rsort( $backups['legacy'] );
		usort(
			$backups['foreign'],
			function ( $a, $b ) {
				return strcmp( basename( $b ), basename( $a ) );
			}
		);

		return $backups;
	}

	/**
	 * Interrupted uploads leave a backup dir without the site archive, and since BKP-20 without metadata.json, which is
	 * uploaded last. Backups of older versions (old layout) may lack metadata.json.
	 *
	 * @param string[] $files       File names in the backup dir.
	 * @param bool     $host_layout Under a <host-id>/ dir, written with metadata.json last.
	 *
	 * @return bool
	 */
	private function is_complete_backup( array $files, $host_layout ) {
		return in_array( $this->site_data['site_url'] . '.zip', $files, true ) && ( ! $host_layout || in_array( 'metadata.json', $files, true ) );
	}

	/**
	 * Dirs directly under $remote_dir and the files in each, in one listing; null when rclone failed.
	 *
	 * @param string      $remote_dir rclone path.
	 * @param string|null $include    rclone --include pattern.
	 *
	 * @return array{dirs:string[],files:array<string,string[]>}|null
	 */
	private function list_remote_tree( $remote_dir, $include = null ) {
		$output = EE::launch( sprintf( 'rclone lsf -R --max-depth 2 %s%s', null === $include ? '' : '--include ' . escapeshellarg( $include ) . ' ', escapeshellarg( $remote_dir ) ) );

		if ( $output->return_code ) {
			// Local and SFTP remotes fail for a missing dir where bucket remotes list nothing (SC-11).
			if ( false !== stripos( $output->stderr, 'directory not found' ) ) {
				return [ 'dirs' => [], 'files' => [] ];
			}
			$this->rclone_error = trim( $output->stderr );

			return null;
		}

		$tree = [ 'dirs' => [], 'files' => [] ];
		foreach ( explode( "\n", $output->stdout ) as $line ) {
			$line = trim( $line );
			// Files directly under $remote_dir have no '/'.
			if ( false === strpos( $line, '/' ) || 0 === strpos( $line, '/' ) ) {
				continue;
			}
			$dir = strtok( $line, '/' );
			if ( ! isset( $tree['files'][ $dir ] ) ) {
				$tree['dirs'][]         = $dir;
				$tree['files'][ $dir ] = [];
			}
			$rest = substr( $line, strlen( $dir ) + 1 );
			if ( false !== $rest && '' !== $rest && false === strpos( $rest, '/' ) ) {
				$tree['files'][ $dir ][] = $rest;
			}
		}

		return $tree;
	}

	/**
	 * Directory names directly under $remote_dir; null when rclone failed.
	 *
	 * @param string $remote_dir rclone path.
	 *
	 * @return string[]|null
	 */
	private function list_remote_dirs( $remote_dir ) {
		$output = EE::launch( sprintf( 'rclone lsf --dirs-only %s', escapeshellarg( $remote_dir ) ) );

		if ( $output->return_code ) {
			// Local and SFTP remotes fail for a missing dir where bucket remotes list nothing (SC-11).
			if ( false !== stripos( $output->stderr, 'directory not found' ) ) {
				return [];
			}
			$this->rclone_error = trim( $output->stderr );

			return null;
		}

		return array_values(
			array_filter(
				array_map(
					function ( $line ) {
						return rtrim( trim( $line ), '/' );
					},
					explode( "\n", $output->stdout )
				),
				'strlen'
			)
		);
	}

	private function is_backup_id( $name ) {
		return 1 === preg_match( self::BACKUP_ID_PATTERN, $name );
	}

	/**
	 * Host directory names never look like backup ids, not even to the unanchored check of older EE versions,
	 * so those neither list nor prune them.
	 *
	 * @param string $id Candidate.
	 *
	 * @return bool
	 */
	private function is_valid_backup_host_id( $id ) {
		return 1 === preg_match( '/^[A-Za-z0-9][A-Za-z0-9._-]{0,62}$/', $id ) && ! preg_match( '/\d{4}-\d{2}-\d{2}-\d{2}-\d{2}-\d{2}/', $id );
	}

	/**
	 * Per-host directory under <rclone-path>/<site>/, so hosts sharing a remote neither restore nor prune each other's
	 * backups (BKP-8). `backup-host-id` in config.yml overrides the id generated once and kept in the EE database.
	 *
	 * @return string
	 */
	private function get_backup_host_id( $create = true ) {
		if ( null !== $this->backup_host_id ) {
			return $this->backup_host_id;
		}

		$configured = trim( (string) get_config_value( 'backup-host-id', '' ) );
		if ( '' !== $configured ) {
			if ( ! $this->is_valid_backup_host_id( $configured ) ) {
				$this->capture_error( 'Invalid backup-host-id in config.yml', self::ERROR_TYPE_CONFIG, 2012 );
				EE::error( sprintf( 'Invalid backup-host-id "%s" in config.yml: use up to 63 letters, digits, ".", "_" or "-", starting with a letter or digit.', $configured ) );
			}

			return $this->backup_host_id = $configured;
		}

		$stored = \EE\Model\Option::get( 'backup-host-id' );
		if ( is_string( $stored ) && $this->is_valid_backup_host_id( $stored ) ) {
			return $this->backup_host_id = $stored;
		}
		if ( ! $create ) {
			return null;
		}

		// Concurrent first backups (cron) must agree on one id.
		$this->fs->mkdir( EE_BACKUP_DIR );
		$lock = fopen( EE_BACKUP_DIR . '/backup-host-id.lock', 'c' );
		if ( $lock ) {
			flock( $lock, LOCK_EX );
		}

		$stored = \EE\Model\Option::get( 'backup-host-id' );
		if ( is_string( $stored ) && $this->is_valid_backup_host_id( $stored ) ) {
			$host_id = $stored;
		} else {
			// Readable in the bucket; the random part keeps two hosts with the same hostname apart.
			$hostname = trim( substr( trim( preg_replace( '/[^a-z0-9-]+/', '-', strtolower( (string) gethostname() ) ), '-' ), 0, 40 ), '-' );
			$host_id  = ( '' === $hostname ? 'host' : $hostname ) . '-' . bin2hex( random_bytes( 4 ) );
			if ( ! $this->is_valid_backup_host_id( $host_id ) ) {
				$host_id = 'host-' . bin2hex( random_bytes( 4 ) );
			}
			\EE\Model\Option::set( 'backup-host-id', $host_id );
		}

		if ( $lock ) {
			flock( $lock, LOCK_UN );
			fclose( $lock );
		}

		return $this->backup_host_id = $host_id;
	}

	/**
	 * Remote path of the backup to restore: $backup_id (own, pre-host-id, or <host-id>/<id>), else this host's newest.
	 *
	 * @param string|null $backup_id Value of --id.
	 *
	 * @return string
	 */
	private function resolve_restore_path( $backup_id = null ) {
		$backups = $this->get_remote_backups();

		if ( null === $backups ) {
			EE::error( 'Error listing remote backups: ' . $this->rclone_error );
		}

		$site_root = $this->get_rclone_config_path();
		$host_root = $this->get_host_backup_root();

		if ( $backup_id ) {
			$backup_id = trim( $backup_id, '/' );
			$own_id    = preg_replace( '#^' . preg_quote( $this->get_backup_host_id() . '/', '#' ) . '#', '', $backup_id );

			if ( in_array( $own_id, $backups['own'], true ) ) {
				return $host_root . '/' . $own_id;
			}
			if ( in_array( $backup_id, $backups['legacy'], true ) || in_array( $backup_id, $backups['foreign'], true ) ) {
				return $site_root . '/' . $backup_id;
			}

			// A bare id seen on another host (e.g. restoring onto a replacement server).
			$matches = array_values(
				array_filter(
					$backups['foreign'],
					function ( $foreign ) use ( $backup_id ) {
						return basename( $foreign ) === $backup_id;
					}
				)
			);
			if ( 1 === count( $matches ) ) {
				EE::warning( sprintf( 'Backup %s was made on another host; restoring %s.', $backup_id, $matches[0] ) );

				return $site_root . '/' . $matches[0];
			}
			if ( count( $matches ) > 1 ) {
				EE::error( sprintf( "Backup %s exists on several hosts:\n%s\nChoose one with --id=<host-id>/<backup-id>.", $backup_id, implode( "\n", $matches ) ) );
			}

			foreach ( $backups['incomplete'] as $incomplete ) {
				if ( $backup_id === $incomplete || $backup_id === basename( $incomplete ) ) {
					EE::error( sprintf( 'Backup %s is incomplete (its upload was interrupted) and cannot be restored. The site was not changed.', $incomplete ) );
				}
			}

			EE::error( "Invalid backup ID provided.\nPlease provide a valid ID from the list using 'ee site backup --list " . $this->site_data['site_url'] . "'." );
		}

		if ( ! empty( $backups['own'] ) ) {
			// E.g. made by an older EE version after a downgrade; it may also come from another host, so it's not taken.
			if ( ! empty( $backups['legacy'] ) && (int) $backups['legacy'][0] > (int) $backups['own'][0] ) {
				EE::warning( sprintf( 'A newer backup in the old shared layout exists (%1$s), possibly from another host. Restore it with --id=%1$s.', $backups['legacy'][0] ) );
			}
			EE::log( 'Restoring from backup: ' . $backups['own'][0] );

			return $host_root . '/' . $backups['own'][0];
		}

		if ( ! empty( $backups['legacy'] ) ) {
			EE::warning( 'This host has no backup of the site in the per-host layout yet; using the newest backup of the old shared layout, which may come from another host that uses the same rclone-path.' );
			EE::log( 'Restoring from backup: ' . $backups['legacy'][0] );

			return $site_root . '/' . $backups['legacy'][0];
		}

		if ( ! empty( $backups['foreign'] ) ) {
			EE::error(
				sprintf(
					"No backup of %s was made on this host (backup host id: %s). Backups made on other hosts:\n%s\nRestore one of them with --id=<host-id>/<backup-id>.",
					$this->site_data['site_url'],
					$this->get_backup_host_id(),
					implode( "\n", $backups['foreign'] )
				)
			);
		}

		EE::error( sprintf( 'No backups found for %s.', $this->site_data['site_url'] ) );
	}

	/**
	 * Remote dir of every backup of the site: this layout's <host-id>/ dirs plus pre-host-id backup ids.
	 *
	 * @return string
	 */
	private function get_rclone_config_path() {

		$rclone_config_path = get_config_value( 'rclone-path', 'easyengine:easyengine' );
		$rclone_config_path = \EE\Utils\trailingslashit( $rclone_config_path ) . $this->site_data['site_url'];

		return $rclone_config_path;
	}

	private function get_host_backup_root() {
		return $this->get_rclone_config_path() . '/' . $this->get_backup_host_id();
	}

	private function get_remote_path( $upload = true ) {
		if ( ! empty( $this->rclone_config_path ) ) {
			return $this->rclone_config_path;
		}

		if ( $upload ) {
			$this->rclone_config_path = $this->get_host_backup_root() . '/' . $this->get_new_backup_id();
		} else {
			// For restore: this host's most recent backup.
			$this->rclone_config_path = $this->resolve_restore_path();
		}

		return $this->rclone_config_path;
	}

	/**
	 * An id this host hasn't used yet. Ids have one-second resolution: a backup that started in the same second as the
	 * previous one uploaded into its directory, and listing and retention counted the two as one (BKP-5).
	 *
	 * @return string
	 */
	private function get_new_backup_id() {
		// The site lock keeps other backups of the site on this host from running meanwhile, so the listing stays valid.
		$existing = $this->list_remote_dirs( $this->get_host_backup_root() );
		// An unchecked id could be an existing backup, which the upload overwrites and its failure path purges.
		if ( null === $existing ) {
			$message = 'Could not list the remote backups to pick a new backup id: ' . $this->rclone_error;
			$this->capture_error( $message, self::ERROR_TYPE_NETWORK, 4001 );
			EE::error( $message );
		}

		for ( $attempt = 1; $attempt <= 4; $attempt++ ) {
			$now = time();
			$id  = $now . '_' . date( 'Y-m-d-H-i-s', $now );
			if ( ! in_array( $id, $existing, true ) ) {
				return $id;
			}
			sleep( 1 );
		}

		// Only a clock set back onto earlier backups gets here.
		$message = sprintf( 'Backup id %s is already used on the remote; check the system clock.', $id );
		$this->capture_error( $message, self::ERROR_TYPE_UNKNOWN, 4001 );
		EE::error( $message );
	}

	/**
	 * `no-of-backups` from config.yml; 0, negative or non-numeric values used to delete every backup (BKP-7).
	 *
	 * @return int At least 1.
	 */
	private function get_no_of_backups() {
		$value = get_config_value( 'no-of-backups', self::DEFAULT_NO_OF_BACKUPS );

		if ( is_int( $value ) || ( is_float( $value ) && floor( $value ) === $value ) || ( is_string( $value ) && ctype_digit( trim( $value ) ) ) ) {
			if ( (int) $value >= 1 ) {
				return (int) $value;
			}
		}

		EE::warning( sprintf( 'Invalid no-of-backups value %s in config.yml: it must be a whole number of at least 1. Keeping the default of %d backups.', is_scalar( $value ) ? '"' . $value . '"' : gettype( $value ), self::DEFAULT_NO_OF_BACKUPS ) );

		return self::DEFAULT_NO_OF_BACKUPS;
	}

	/**
	 * Read currently-available memory in MB.
	 *
	 * Pins `LC_ALL=C` so the `Mem:` label and column layout stay stable across
	 * locales, locates the "available" column by its header name (rather than a
	 * fixed field index, which differs across `free`/procps versions) and falls
	 * back to the "free" column on older builds that have no "available" column.
	 *
	 * @return int Available memory in MB (0 if it cannot be determined, in which
	 *             case the resource helpers fall back to their safe minimums).
	 */
	private function get_available_ram_mb() {
		$command = "LC_ALL=C free -m | awk 'NR==1{for(i=1;i<=NF;i++) if(\$i==\"available\") c=i+1} /^Mem:/{print (c ? \$c : \$4)}'";

		return intval( EE::launch( $command )->stdout );
	}

	private function rclone_download( $path ) {
		$cpu_cores     = intval( EE::launch( 'nproc' )->stdout );
		$available_ram = $this->get_available_ram_mb();

		// Derive the memory-safe transfer count and the total RAM budget from the
		// shared helper (is_s3 = false: downloads allocate no S3 multipart-upload
		// buffers). The budget is reused below rather than recomputed.
		$res        = $this->compute_rclone_resources( $cpu_cores, $available_ram, false );
		$transfers  = $res['transfers'];
		$budget     = $res['budget'];     // MB; available_ram * rclone-mem-fraction.
		$max_buffer = $res['max_buffer']; // MB.

		// Per concurrent --transfers a download holds one --buffer-size read-ahead
		// buffer plus, for files above rclone's --multi-thread-cutoff,
		// --multi-thread-streams streams -- each with a
		// --multi-thread-write-buffer-size buffer and one in-flight
		// --multi-thread-chunk-size range. The whole footprint must fit ONE budget:
		//
		//     transfers * ( buffer_size + multi_thread_streams * per_stream_mem ) <= budget
		//
		// so each transfer's share of the budget is split between the read-ahead
		// buffer (up to half, capped at $max_buffer) and the multi-thread streams.
		// Both scale with available RAM; on a tight budget streams floor at 1. The
		// previous code budgeted the streams against the full budget independently
		// of the read-ahead buffers, so the two pools could together reach ~2x the
		// intended fraction and still OOM during restore/rollback.
		$mt_write_buffer = max( 1, intval( get_config_value( 'rclone-mt-write-buffer-size', 128 ) ) ); // KiB; rclone default.
		$mt_chunk_size   = max( 1, intval( get_config_value( 'rclone-mt-chunk-size', 64 ) ) );         // MB; rclone default.
		$per_stream_mem  = ( $mt_write_buffer / 1024 ) + $mt_chunk_size;                               // MB.

		// Reduce transfers until each transfer's share of the budget can hold the
		// minimum read-ahead buffer plus at least one stream, so the combined
		// footprint stays within budget whenever the budget allows it at all.
		$min_per_transfer = 16 + (int) ceil( $per_stream_mem );
		while ( $transfers > 1 && intval( floor( $budget / $transfers ) ) < $min_per_transfer ) {
			$transfers--;
		}
		$per_transfer = max( $min_per_transfer, intval( floor( $budget / $transfers ) ) );

		// Give the read-ahead buffer up to half the share (capped at $max_buffer)
		// but always leave room for at least one stream; spend the rest on streams.
		$buffer_mb     = min( intval( floor( $per_transfer / 2 ) ), $max_buffer, $per_transfer - (int) ceil( $per_stream_mem ) );
		$buffer_mb     = max( 16, $buffer_mb );
		$stream_budget = $per_transfer - $buffer_mb;
		$mt_streams    = max( 1, min( $cpu_cores * 2, 32, intval( floor( $stream_budget / $per_stream_mem ) ) ) );
		$buffer_size   = $buffer_mb . 'M';

		$mt_flags = sprintf( '--multi-thread-streams %d --multi-thread-write-buffer-size %dKi', $mt_streams, $mt_write_buffer );
		$mt_flags .= sprintf( ' --multi-thread-chunk-size %dM', $mt_chunk_size );

		EE::debug( sprintf(
			'rclone download tuning: available_ram=%dMB budget=%dMB transfers=%d buffer-size=%s multi-thread-streams=%d mt-write-buffer=%dKi mt-chunk-size=%dM (est. peak ~%dMB)',
			$available_ram,
			$budget,
			$transfers,
			$buffer_size,
			$mt_streams,
			$mt_write_buffer,
			$mt_chunk_size,
			(int) ( $transfers * ( $buffer_mb + $mt_streams * $per_stream_mem ) )
		) );

		$command = sprintf( "rclone copy -P --transfers %d --buffer-size %s %s %s %s", $transfers, $buffer_size, $mt_flags, escapeshellarg( $this->get_remote_path( false ) ), escapeshellarg( $path ) );
		$output  = EE::launch( $command );

		if ( $output->return_code ) {
			EE::error( 'Error downloading backup from remote storage.' );
		} else {
			EE::success( "Backup downloaded from remote storage." );
		}
	}


	/**
	 * Whether the configured rclone remote is an S3 backend.
	 *
	 * Resolves the remote name from `rclone-path` (instead of assuming
	 * `easyengine`) and compares the backend's exact `type` value to `s3`,
	 * rather than substring-matching the raw `rclone config show` output -- which
	 * could both miss a non-`easyengine` remote and false-positive on any line
	 * whose value merely contains the substring `s3`. All S3-compatible providers
	 * (AWS, Spaces, Wasabi, MinIO, ...) share `type = s3`, so an exact match on
	 * the type value covers them.
	 *
	 * @return bool
	 */
	private function is_s3_remote() {
		$rclone_path = get_config_value( 'rclone-path', 'easyengine:easyengine' );
		$remote      = explode( ':', $rclone_path )[0];

		$command = sprintf( "rclone config show %s | awk -F '=' '/^[[:space:]]*type[[:space:]]*=/ {gsub(/[[:space:]]/, \"\", \$2); print \$2; exit}'", escapeshellarg( $remote ) );
		$type    = trim( EE::launch( $command )->stdout );

		return ( 's3' === $type );
	}

	private function rclone_upload( $path ) {
		$cpu_cores     = intval( EE::launch( 'nproc' )->stdout );
		$available_ram = $this->get_available_ram_mb();

		// Detect S3 backends, which require additional multipart-upload tuning.
		$is_s3 = $this->is_s3_remote();

		$res         = $this->compute_rclone_resources( $cpu_cores, $available_ram, $is_s3 );
		$transfers   = $res['transfers'];
		$buffer_size = $res['buffer_size'] . 'M';

		$s3_flag = '';
		if ( $is_s3 ) {
			$s3_flag = sprintf( ' --s3-chunk-size=%dM --s3-upload-concurrency %d', $res['s3_chunk_size'], $res['s3_concurrency'] );
		}

		EE::debug( sprintf(
			'rclone upload tuning: available_ram=%dMB transfers=%d buffer-size=%s s3=%s s3-chunk-size=%dM s3-upload-concurrency=%d (est. peak ~%dMB)',
			$available_ram,
			$transfers,
			$buffer_size,
			$is_s3 ? 'yes' : 'no',
			$res['s3_chunk_size'],
			$res['s3_concurrency'],
			$transfers * ( $res['buffer_size'] + ( $res['s3_chunk_size'] * $res['s3_concurrency'] ) )
		) );

		// metadata.json goes last: a backup dir without it is an interrupted upload, which listing, restore and retention
		// skip (BKP-20).
		$command = sprintf( "rclone copy -P %s --transfers %d --checkers %d --buffer-size %s --exclude /metadata.json %s %s", $s3_flag, $transfers, $transfers, $buffer_size, escapeshellarg( $path ), escapeshellarg( $this->get_remote_path() ) );
		$output  = EE::launch( $command );
		if ( $output->return_code ) {
			$this->capture_error(
				'Failed to upload backup to remote storage via rclone',
				self::ERROR_TYPE_NETWORK,
				4001
			);
			// The data itself is incomplete, so this run's dir is no backup. Best effort; whatever stays (e.g. after a kill) is
			// skipped as incomplete, and a later backup prunes it unless it holds the site archive.
			$this->purge_remote_backup( $this->get_remote_path() );
			EE::error( 'Error uploading backup to remote storage. ' . trim( $output->stderr ) );
		}

		// `rclone copy --include` below exits 0 when nothing matches (--error-on-no-transfer needs rclone 1.52).
		if ( ! is_file( $path . '/metadata.json' ) ) {
			$message = sprintf( 'Backup files were uploaded to %s and kept, but the local metadata.json is missing.', $this->get_remote_path() );
			$this->capture_error( $message, self::ERROR_TYPE_FILESYSTEM, 3006 );
			EE::error( $message );
		}

		// Not `copyto`: for a single new file rclone sends S3 CreateBucket first, which bucket-scoped keys are denied.
		$command = sprintf( 'rclone copy --include /metadata.json %s %s', escapeshellarg( $path ), escapeshellarg( $this->get_remote_path() ) );
		$output  = EE::launch( $command );
		if ( $output->return_code ) {
			// All data arrived and only metadata.json failed: keep the uploaded files, never delete them here.
			$message = sprintf( 'Backup files were uploaded to %s, but metadata.json could not be uploaded; the uploaded files were kept.', $this->get_remote_path() );
			$this->capture_error( $message, self::ERROR_TYPE_NETWORK, 4001 );
			EE::error( $message . ' ' . trim( $output->stderr ) );
		} else {

			EE::success( 'Backup uploaded to remote storage. Remote path: ' . $this->get_remote_path() );

			// Kept for the error reported if the success callback fails (only when using dash-auth)
			if ( $this->dash_auth_enabled ) {
				$this->dash_new_backup_path = $this->get_remote_path();
			}

			// Only delete old backups immediately if NOT using dash-auth
			// If using dash-auth, cleanup happens after API callback succeeds
			if ( ! $this->dash_auth_enabled ) {
				$this->cleanup_old_backups();
			}
		}
	}

	/**
	 * Compute memory-safe rclone transfer settings shared by upload and download.
	 *
	 * rclone allocates one `--buffer-size` read-ahead buffer per concurrent
	 * `--transfers`, and, for S3 uploads, an additional
	 * `--s3-chunk-size * --s3-upload-concurrency` multipart buffer per transfer.
	 * The upload in-memory footprint is therefore:
	 *
	 *     transfers * ( buffer_size + s3_chunk_size * s3_upload_concurrency )
	 *
	 * The previous implementation set `buffer_size = available_ram / transfers`,
	 * which made the read-ahead buffers alone consume ~100% of available memory
	 * (e.g. `--buffer-size 1328M --transfers 2` on a 4 GB host) and routinely
	 * triggered the OOM killer during backups. This helper instead caps rclone's
	 * total footprint at a fraction of currently-available memory, while still
	 * scaling parallelism and buffer size up on larger hosts so spare RAM is used.
	 *
	 * The returned `budget` (and `max_buffer`) let callers that allocate further
	 * buffer pools -- e.g. `rclone_download()` sizing `--multi-thread-streams` --
	 * stay within the same single budget instead of recomputing their own.
	 *
	 * Tunable via global config: `rclone-mem-fraction` (default 0.5) and
	 * `rclone-max-buffer-size` in MB (default 256).
	 *
	 * @param int  $cpu_cores     Number of CPU cores (nproc).
	 * @param int  $available_ram Currently available memory in MB.
	 * @param bool $is_s3         Whether the remote is an S3 backend.
	 *
	 * @return array{transfers:int,buffer_size:int,s3_concurrency:int,s3_chunk_size:int,budget:int,max_buffer:int}
	 */
	private function compute_rclone_resources( $cpu_cores, $available_ram, $is_s3 ) {
		$cpu_cores     = max( 1, intval( $cpu_cores ) );
		$available_ram = max( 0, intval( $available_ram ) );

		// Fraction of *available* RAM rclone may use, clamped to a safe range so
		// a backup never starves the host (MariaDB, PHP-FPM, nginx) or itself.
		$mem_fraction = floatval( get_config_value( 'rclone-mem-fraction', 0.5 ) );
		$mem_fraction = min( 0.9, max( 0.1, $mem_fraction ) );

		$min_buffer    = 16; // rclone's default; never go below it.
		$max_buffer    = max( $min_buffer, intval( get_config_value( 'rclone-max-buffer-size', 256 ) ) );
		$s3_chunk_size = $is_s3 ? 64 : 0;

		// Total memory budget for rclone transfer/multipart buffers.
		$budget = (int) floor( $available_ram * $mem_fraction );

		// Desired parallelism, scaled with cores but capped to sane bounds.
		$transfers      = max( 2, min( $cpu_cores, 8 ) );
		$s3_concurrency = $is_s3 ? max( 2, min( $cpu_cores * 2, 32 ) ) : 0;

		// If the budget can't fit the desired parallelism even at the minimum
		// buffer size, first shrink S3 multipart concurrency (the biggest memory
		// lever at 64M/chunk), then the number of parallel transfers. Both may
		// fall to 1 on extremely tight budgets so the helper honours its own cap
		// whenever the budget allows it at all (the desired floor stays at 2).
		while ( $is_s3 && $s3_concurrency > 1 &&
			$transfers * ( $min_buffer + $s3_chunk_size * $s3_concurrency ) > $budget ) {
			$s3_concurrency = max( 1, intval( $s3_concurrency / 2 ) );
		}
		while ( $transfers > 1 &&
			$transfers * ( $min_buffer + $s3_chunk_size * $s3_concurrency ) > $budget ) {
			$transfers--;
		}

		// Spend whatever budget remains after reserving S3 multipart buffers on
		// the read-ahead buffer, clamped to [$min_buffer, $max_buffer].
		$per_transfer_budget = intval( floor( $budget / $transfers ) );
		$buffer_size         = $per_transfer_budget - ( $s3_chunk_size * $s3_concurrency );
		$buffer_size         = max( $min_buffer, min( $buffer_size, $max_buffer ) );

		return [
			'transfers'      => $transfers,
			'buffer_size'    => $buffer_size,
			's3_concurrency' => $s3_concurrency,
			's3_chunk_size'  => $s3_chunk_size,
			'budget'         => $budget,
			'max_buffer'     => $max_buffer,
		];
	}

	/**
	 * Delete old backups from remote storage after successful upload.
	 * Keeps only the configured number of most recent backups.
	 */
	private function cleanup_old_backups() {
		$no_of_backups = $this->get_no_of_backups();
		$host_root     = $this->get_host_backup_root();
		$current       = basename( $this->get_remote_path() );

		// Only this host's backups: pre-host-id ones and other hosts' are never pruned here (BKP-8).
		$tree = $this->list_remote_tree( $host_root );

		if ( null === $tree ) {
			EE::warning( 'Could not list remote backups; old backups were not cleaned up.' );

			return;
		}

		$backups    = [];
		$incomplete = [];
		foreach ( array_filter( $tree['dirs'], [ $this, 'is_backup_id' ] ) as $id ) {
			if ( $this->is_complete_backup( $tree['files'][ $id ], true ) ) {
				$backups[] = $id;
			} elseif ( strcmp( $id, $current ) < 0 ) {
				// Interrupted uploads don't count as backups (BKP-20). Only older ones go: a newer one can be another run's
				// upload in progress, since the site lock is released before the EasyEngine Dashboard callback.
				if ( $this->is_complete_backup( $tree['files'][ $id ], false ) ) {
					// The site archive is there, so this can be a full backup whose metadata.json upload failed: never delete it here.
					$warning = 'Kept backup %s, not counted toward no-of-backups: it has the site archive but no metadata.json, so list and restore skip it.';
					EE::warning( sprintf( $warning, $id ) );
				} else {
					$incomplete[] = $id;
				}
			}
		}
		rsort( $backups );

		// Exactly no-of-backups are kept; `> N + 1` kept N + 1 every other run (SC-10).
		// Never the backup this run just uploaded, whatever the sort order says (BKP-7).
		$backups_to_delete = count( $backups ) > $no_of_backups ? array_diff( array_slice( $backups, $no_of_backups ), [ $current ] ) : [];

		foreach ( $incomplete as $backup ) {
			EE::log( 'Deleting incomplete backup (interrupted upload): ' . $backup );
			$this->purge_remote_backup( $host_root . '/' . $backup );
		}

		if ( ! empty( $backups_to_delete ) ) {
			EE::log( sprintf( 'Cleaning up old backups. Keeping %d most recent backups.', $no_of_backups ) );
			foreach ( $backups_to_delete as $backup ) {
				EE::log( 'Deleting old backup: ' . $backup );
				$this->purge_remote_backup( $host_root . '/' . $backup );
			}
			EE::success( sprintf( 'Cleaned up %d old backup(s).', count( $backups_to_delete ) ) );
		} else {
			EE::debug( sprintf( 'No cleanup needed. Current backups: %d, Maximum allowed: %d', count( $backups ), $no_of_backups ) );
		}

		// Old-layout backups carry no host identity, so they may be another host's; they are never pruned (BKP-21).
		$legacy = $this->list_remote_dirs( $this->get_rclone_config_path() );
		$legacy = null === $legacy ? [] : array_filter( $legacy, [ $this, 'is_backup_id' ] );
		if ( ! empty( $legacy ) ) {
			EE::log( sprintf( '%d backup(s) of this site in the old shared layout (%s/<backup-id>) are not pruned automatically, since they may belong to another host using the same rclone-path. Delete them by hand when they are no longer needed.', count( $legacy ), $this->get_rclone_config_path() ) );
		}
	}

	/**
	 * @param string $path rclone path of one backup dir.
	 *
	 * @return bool
	 */
	private function purge_remote_backup( $path ) {
		$result = EE::launch( sprintf( 'rclone purge %s', escapeshellarg( $path ) ) );
		if ( $result->return_code ) {
			EE::warning( 'Failed to delete backup: ' . basename( $path ) );

			return false;
		}
		EE::debug( 'Successfully deleted backup: ' . basename( $path ) );

		return true;
	}

	private function restore_nginx_conf( $backup_dir ) {
		$backup_file = $backup_dir . '/conf.zip';

		EE::log( 'Restoring nginx configuration.' );

		if ( ! $this->fs->exists( $backup_file ) ) {
			$this->rclone_download( $backup_dir );
		}

		$restore_command = sprintf( 'cd %s && unzip -o conf.zip < /dev/null', escapeshellarg( $backup_dir ) );
		$this->exec_or_fail( $restore_command, 'Failed to extract the configuration from the backup.' );

		if ( $this->fs->exists( $backup_dir . '/nginx' ) ) {
			$restore_command = sprintf( 'rsync -a %s %s', escapeshellarg( $backup_dir . '/nginx/' ), escapeshellarg( EE_ROOT_DIR . '/sites/' . $this->site_data['site_url'] . '/config/nginx/' ) );
			$this->exec_or_fail( $restore_command, 'Failed to restore the nginx configuration.' );
		}
	}


	private function restore_php_conf( $backup_dir ) {
		$backup_file = $backup_dir . '/conf.zip';

		EE::log( 'Restoring php configuration.' );
		if ( ! $this->fs->exists( $backup_file ) ) {
			$this->rclone_download( $backup_dir );
		}
		if ( ! $this->fs->exists( sprintf( '%s/php', $backup_dir ) ) ) {
			$restore_command = sprintf( 'cd %s && unzip -o conf.zip < /dev/null', escapeshellarg( $backup_dir ) );
			$this->exec_or_fail( $restore_command, 'Failed to extract the configuration from the backup.' );
		}

		$source  = $backup_dir . '/php';
		$entries = [];
		clearstatcache( true );
		// Some 7-Zip versions store config/php itself as a link, which points back at the live volume.
		if ( is_link( $source ) ) {
			EE::warning( 'Could not restore the php config: the backup holds a symlink instead of it.' );
		} elseif ( is_dir( $source ) ) {
			$refused = [];
			foreach ( [ 'php', 'php/php.ini', 'php/conf.d', 'php/conf.d/custom.ini' ] as $path ) {
				$this->list_php_conf_backup( $source, $path, false, $entries, $refused );
			}
			$this->list_php_conf_backup( $source, 'php-fpm.d', true, $entries, $refused );
			foreach ( $refused as $path => $reason ) {
				EE::warning( "Could not restore config/php/$path: $reason." );
			}
		}

		try {
			// custom.ini too: keep_session_upload_progress_off() may change it when the backup has none.
			$this->snapshot_php_conf( array_values( array_unique( array_merge( [ 'php', 'php/conf.d', 'php/conf.d/custom.ini' ], array_map( 'strval', array_keys( $entries ) ) ) ) ) );
		} catch ( \Exception $e ) {
			EE::error( 'Could not save the current php configuration (' . $e->getMessage() . ').' );
		}
		try {
			$this->restore_php_conf_files( $source, $entries );
		} catch ( \Exception $e ) {
			// Fails the restore, so the rollback puts the previous config back.
			EE::error( 'Failed to restore the php configuration: ' . $e->getMessage() );
		}

		$this->keep_session_upload_progress_off();
	}

	/**
	 * Copy the backed-up php-fpm.d tree, php.ini and custom.ini over the site's ones.
	 *
	 * The container can swap anything in its config volume, so existing files are written in place through checked handles and missing entries are created inside the container; the backup came from that volume too, so it may hold only directories and regular files.
	 * Permission bits come from the backup; owners don't (the backup has none), so a created entry belongs to its parent's owner and an existing one keeps its own.
	 *
	 * @param string $source  Extracted `php` directory of the backup.
	 * @param array  $entries Path => lstat() from list_php_conf_backup(), parents first.
	 *
	 * @throws \Exception On the first entry that can't be restored.
	 */
	private function restore_php_conf_files( $source, array $entries ) {

		$site_dir               = EE_ROOT_DIR . '/sites/' . $this->site_data['site_url'];
		$this->php_container_id = null;
		$skipped                = [];
		$mode_not_set           = [];
		$dir_modes              = [];
		$set_mode               = function ( $path, $mode ) use ( &$mode_not_set ) {
			try {
				if ( ! $this->php_container_op( 'mode', $path, $mode ) ) {
					throw new \Exception( 'could not change it in its php container' );
				}

				return true;
			} catch ( \Exception $e ) {
				$mode_not_set[] = "config/php/$path ({$e->getMessage()})";

				return false;
			}
		};
		foreach ( $entries as $path => $stat ) {
			$path    = (string) $path;
			$is_dir  = 0040000 === ( $stat['mode'] & 0170000 );
			$mode    = sprintf( '%04o', $stat['mode'] & 0777 );
			// A directory stays writable and searchable by its owner until everything below it is restored.
			$mode_now = $is_dir ? sprintf( '%04o', $stat['mode'] & 0777 | 0700 ) : $mode;
			$parent  = dirname( $path );
			if ( isset( $skipped[ $parent ] ) ) {
				$skipped[ $path ] = true;
				continue;
			}
			try {
				$content = $is_dir ? null : \EE\Site\Utils\get_container_file_contents( "$source/$path", realpath( $source ) . ( '.' === $parent ? '' : "/$parent" ) );
				list( $dir, $dest ) = $this->php_conf_dest( $site_dir, $path );
				clearstatcache( true );
				$current = @lstat( $dest );
				if ( realpath( $dir ) !== $dir ) {
					throw new \Exception( "config/php/$parent is not a directory, or a directory above it is a symlink" );
				}
				// Not when it is skipped below.
				if ( 'php/php.ini' === $path && ! $is_dir && ( $current || 'Darwin' !== PHP_OS_FAMILY ) ) {
					$content = $this->drop_deprecated_session_sid_settings( $content, $source, $entries, $site_dir );
				}
				if ( ! $current ) {
					// On macOS config/php isn't mounted (only custom.ini is), so an entry missing there has no effect, as before.
					if ( 'Darwin' === PHP_OS_FAMILY ) {
						EE::debug( "Not restoring config/php/$path: missing in the site." );
						$skipped[ $path ] = true;
						continue;
					}
					if ( ! $this->php_container_op( $is_dir ? 'dir' : 'file', $path, $mode_now, $content ) ) {
						$mode_not_set[] = "config/php/$path (could not change it in its php container)";
					} elseif ( $mode_now !== $mode ) {
						$dir_modes[ $path ] = $mode;
					}
				} elseif ( $is_dir ) {
					if ( 0040000 !== ( $current['mode'] & 0170000 ) || realpath( $dest ) !== $dest ) {
						throw new \Exception( 'it is not a directory in the site' );
					}
				} else {
					\EE\Site\Utils\put_container_file_contents( $dest, $dir, $content );
				}
			} catch ( \Exception $e ) {
				throw new \Exception( "config/php/$path ({$e->getMessage()})", 0, $e );
			}
			// Not on macOS, where the container doesn't see config/php.
			if ( $current && 'Darwin' !== PHP_OS_FAMILY ) {
				if ( ( sprintf( '%04o', $current['mode'] & 0777 ) === $mode_now || $set_mode( $path, $mode_now ) ) && $mode_now !== $mode ) {
					$dir_modes[ $path ] = $mode;
				}
			}
		}
		// Deepest first, so a directory is tightened only after everything below it.
		foreach ( array_reverse( $dir_modes, true ) as $path => $mode ) {
			$set_mode( $path, $mode );
		}
		if ( $mode_not_set ) {
			EE::warning( 'Restored, but could not set the backed-up mode of: ' . implode( ', ', $mode_not_set ) . '.' );
		}
	}

	/**
	 * A backup taken before v4.14.0 brings back session.sid_length and session.sid_bits_per_character, which PHP 8.4+
	 * reports as deprecated, and the migration that removed them doesn't run again; remove them the same way.
	 *
	 * @param string $content php.ini from the backup.
	 * @param string $source  Extracted `php` directory of the backup.
	 * @param array  $entries Path => lstat() from list_php_conf_backup().
	 * @param string $site_dir Site root.
	 *
	 * @return string The content to restore.
	 */
	private function drop_deprecated_session_sid_settings( $content, $source, array $entries, $site_dir ) {
		$php_version = (string) ( $this->site_data['php_version'] ?? '' );
		if ( ! \EE\Site\Utils\php_deprecates_session_sid_settings( $php_version ) ) {
			return $content;
		}

		$custom = 'php/conf.d/custom.ini';
		try {
			list( $new_content, $removed ) = \EE\Site\Utils\strip_session_sid_settings( $content );
			// Only the shipped quick reference: nothing to remove.
			if ( ! $removed ) {
				return $content;
			}
			// PHP reads conf.d/custom.ini after php.ini and resolves its ${...} from there: the backup's, or the site's own when the backup has none.
			if ( isset( $entries[ $custom ] ) ) {
				if ( 0100000 === ( $entries[ $custom ]['mode'] & 0170000 )
					&& \EE\Site\Utils\references_session_sid_settings( \EE\Site\Utils\get_container_file_contents( "$source/$custom", realpath( $source ) . '/php/conf.d' ) ) ) {
					throw new \Exception( 'the restored custom.ini refers to them as ${...}, which PHP would then read as empty or as its fallback, so the file was left as it is; remove session.sid_length and session.sid_bits_per_character by hand.' );
				}
			} else {
				$conf_d = realpath( \EE\Site\Utils\site_php_conf_dir( $site_dir ) );
				if ( false !== $conf_d && ( file_exists( "$conf_d/custom.ini" ) || is_link( "$conf_d/custom.ini" ) )
					&& \EE\Site\Utils\references_session_sid_settings( \EE\Site\Utils\get_container_file_contents( "$conf_d/custom.ini", $conf_d ) ) ) {
					throw new \Exception( 'the site\'s custom.ini, which the backup doesn\'t replace, refers to them as ${...}, which PHP would then read as empty or as its fallback, so the file was left as it is; remove session.sid_length and session.sid_bits_per_character by hand.' );
				}
			}

			// Next to the migration's copies (`ee site backup` and `ee site restore` empty EE_BACKUP_DIR/<site>/), but never in the same dir, even within the same second.
			$root = EE_BACKUP_DIR . '/session-sid-settings-' . date( 'Ymd-His' ) . '-restore-' . getmypid();
			$file = '/' . $this->site_data['site_url'] . '/php.ini';
			// Journaled before the copy exists, so a rollback finds it even after a kill right after the write.
			$this->restore_txn['sid_copy'] = $root . $file;
			try {
				$this->write_restore_journal();
				$this->fs->mkdir( dirname( $root . $file ), 0700 );
				$this->fs->dumpFile( $root . $file, $content );
			} catch ( \Exception $e ) {
				unset( $this->restore_txn['sid_copy'] );
				// rmdir() refuses a dir that holds other sites' copies.
				@rmdir( dirname( $root . $file ) ); // phpcs:ignore Generic.PHP.NoSilencedErrors.Discouraged -- best effort.
				@rmdir( $root ); // phpcs:ignore Generic.PHP.NoSilencedErrors.Discouraged -- best effort.
				throw new \Exception( "could not save a copy of it ({$e->getMessage()}), so it was left as it is; remove session.sid_length and session.sid_bits_per_character by hand." );
			}
		} catch ( \Exception $e ) {
			EE::warning( 'Could not remove the session ID settings deprecated as of PHP 8.4 from the restored php.ini: ' . $e->getMessage() );

			return $content;
		}
		// The lines come from the archive: printable ASCII only, since an 8-bit terminal reads any byte 0x80-0x9F as a control character.
		$lines   = array_map(
			function ( $line ) {
				return '`' . preg_replace( '/[^\t\x20-\x7E]/', '?', (string) $line ) . '`';
			},
			array_keys( $removed )
		);
		$message = sprintf( 'Removed %s from the restored php.ini: deprecated as of PHP 8.4, so PHP now uses its default. The php.ini from the backup is saved as %s.', implode( ', ', $lines ), $root . $file );
		// Only a value the user set is worth a warning, as in the migration. Printed after the commit: a rollback puts the previous php.ini back.
		$this->sid_settings_notice = [ in_array( false, $removed, true ), $message ];

		return $new_content;
	}

	/**
	 * @param string $site_dir Site root.
	 * @param string $path     Path below config/php.
	 *
	 * @return string[] Real path of the parent directory, and the entry's path in it.
	 * @throws \Exception
	 */
	private function php_conf_dest( $site_dir, $path ) {
		$parent = dirname( $path );
		$dir    = rtrim( \EE\Site\Utils\site_php_conf_dir( $site_dir, '.' === $parent ? '' : $parent ), '/' );

		return [ $dir, "$dir/" . basename( $path ) ];
	}

	/**
	 * Save what the php config has at each path the restore may write, read through checked handles, so a rollback can put it back.
	 *
	 * @param string[] $paths Paths below config/php, parents first.
	 *
	 * @throws \Exception When an entry is neither missing, a directory nor a regular file in its real directory.
	 */
	private function snapshot_php_conf( array $paths ) {
		$site_dir = EE_ROOT_DIR . '/sites/' . $this->site_data['site_url'];
		$saved    = $this->restore_txn['stage'] . '/config-before/php';
		$this->fs->remove( $saved );
		$this->fs->mkdir( $saved, 0700 );

		$types    = [];
		$manifest = [];
		foreach ( $paths as $i => $path ) {
			$parent = dirname( $path );
			$entry  = [
				'path' => base64_encode( $path ),
				'type' => 'missing',
			];
			if ( '.' === $parent || 'dir' === ( $types[ $parent ] ?? '' ) ) {
				list( $dir, $dest ) = $this->php_conf_dest( $site_dir, $path );
				clearstatcache( true );
				if ( realpath( $dir ) !== $dir ) {
					throw new \Exception( "config/php/$parent is not a directory, or a directory above it is a symlink" );
				}
				$stat = @lstat( $dest );
				$type = $stat ? $stat['mode'] & 0170000 : 0;
				if ( 0040000 === $type || 0100000 === $type ) {
					$entry['type'] = 0040000 === $type ? 'dir' : 'file';
					$entry['mode'] = sprintf( '%04o', $stat['mode'] & 0777 );
				}
				if ( 0100000 === $type ) {
					$this->fs->dumpFile( "$saved/$i", \EE\Site\Utils\get_container_file_contents( $dest, $dir ) );
					$entry['saved'] = (string) $i;
				} elseif ( $stat && 0040000 !== $type ) {
					throw new \Exception( "config/php/$path is not a regular file or directory" );
				}
			}
			$types[ $path ] = $entry['type'];
			$manifest[]     = $entry;
		}
		$this->fs->dumpFile( "$saved/manifest.json", json_encode( $manifest ) );

		$this->restore_txn['php_conf'] = true;
		$this->write_restore_journal();
	}

	/**
	 * Put back what snapshot_php_conf() saved: remove what the restore created, then write back the saved files, then the modes.
	 * Only through checked handles and the site's php container, as the restore wrote it. Best effort.
	 *
	 * @param string $stage Restore stage.
	 *
	 * @return bool
	 */
	private function rollback_php_conf( $stage ) {
		$saved    = $stage . '/config-before/php';
		$manifest = is_file( "$saved/manifest.json" ) ? json_decode( (string) file_get_contents( "$saved/manifest.json" ), true ) : null;
		if ( ! is_array( $manifest ) ) {
			EE::warning( 'Could not put back the php configuration: its saved copy is missing.' );

			return false;
		}

		$site_dir               = EE_ROOT_DIR . '/sites/' . $this->site_data['site_url'];
		$darwin                 = 'Darwin' === PHP_OS_FAMILY;
		$this->php_container_id = null;
		$ok                     = true;
		$entries                = [];
		foreach ( $manifest as $entry ) {
			$path = is_array( $entry ) && isset( $entry['path'], $entry['type'] ) ? base64_decode( $entry['path'], true ) : false;
			if ( false === $path || ! preg_match( '#^(php-fpm\.d|php)(/[^/]+)*$#', $path ) || preg_match( '#(^|/)\.\.?(/|$)|[\x00-\x1f\x7f]#', $path ) ) {
				EE::warning( 'Could not put back the php configuration: its saved copy is damaged.' );

				return false;
			}
			$entries[ $path ] = $entry;
		}
		$fail = function ( $path, \Exception $e ) use ( &$ok ) {
			EE::warning( "Could not put back config/php/$path ({$e->getMessage()})." );
			$ok = false;
		};

		// What the restore created, deepest first (the restore creates nothing on macOS).
		foreach ( $darwin ? [] : array_reverse( $entries, true ) as $path => $entry ) {
			if ( 'missing' !== $entry['type'] ) {
				continue;
			}
			try {
				list( , $dest ) = $this->php_conf_dest( $site_dir, (string) $path );
				clearstatcache( true );
				if ( false !== @lstat( $dest ) ) {
					$this->php_container_op( 'remove', (string) $path, '0000' );
				}
			} catch ( \Exception $e ) {
				$fail( $path, $e );
			}
		}

		foreach ( $entries as $path => $entry ) {
			$path = (string) $path;
			if ( 'missing' === $entry['type'] ) {
				continue;
			}
			try {
				$content = null;
				if ( 'file' === $entry['type'] ) {
					$content = preg_match( '/^\d+$/', (string) $entry['saved'] ) ? file_get_contents( "$saved/{$entry['saved']}" ) : false;
					if ( false === $content ) {
						throw new \Exception( 'its saved copy is missing' );
					}
				}
				list( $dir, $dest ) = $this->php_conf_dest( $site_dir, $path );
				clearstatcache( true );
				$current = @lstat( $dest );
				if ( realpath( $dir ) !== $dir ) {
					throw new \Exception( 'a directory above it is not a directory, or is a symlink' );
				}
				if ( ! $current ) {
					if ( $darwin ) {
						throw new \Exception( 'it is missing' );
					}
					$this->php_container_op( 'file' === $entry['type'] ? 'file' : 'dir', $path, 'dir' === $entry['type'] ? sprintf( '%04o', octdec( $entry['mode'] ) | 0700 ) : $entry['mode'], $content );
				} elseif ( 'dir' === $entry['type'] ) {
					if ( 0040000 !== ( $current['mode'] & 0170000 ) || realpath( $dest ) !== $dest ) {
						throw new \Exception( 'it is no longer a directory' );
					}
				} else {
					\EE\Site\Utils\put_container_file_contents( $dest, $dir, $content );
				}
			} catch ( \Exception $e ) {
				$fail( $path, $e );
			}
		}

		// Modes last and deepest first, so a directory is tightened only after everything below it.
		foreach ( $darwin ? [] : array_reverse( $entries, true ) as $path => $entry ) {
			if ( 'missing' === $entry['type'] ) {
				continue;
			}
			try {
				list( , $dest ) = $this->php_conf_dest( $site_dir, (string) $path );
				clearstatcache( true );
				$current = @lstat( $dest );
				if ( $current && sprintf( '%04o', $current['mode'] & 0777 ) !== $entry['mode'] && ! $this->php_container_op( 'mode', (string) $path, $entry['mode'] ) ) {
					throw new \Exception( 'could not set its mode' );
				}
			} catch ( \Exception $e ) {
				$fail( $path, $e );
			}
		}

		return $ok;
	}

	/**
	 * Collect a backed-up entry below the extracted `php` directory, and with $recurse everything below it, parents first.
	 *
	 * @param string $source  Extracted `php` directory of the backup.
	 * @param string $path    Path below it.
	 * @param bool   $recurse Whether to collect a directory's entries.
	 * @param array  $entries Path => lstat() of each directory and regular file.
	 * @param array  $refused Path => reason for each entry that is skipped.
	 * @param int    $depth   Directory depth.
	 *
	 * @return bool False once the entry limit is reached.
	 */
	private function list_php_conf_backup( $source, $path, $recurse, array &$entries, array &$refused, $depth = 0 ) {

		$parent = dirname( $path );
		if ( '.' !== $parent && ! isset( $entries[ $parent ] ) ) {
			return true;
		}
		$shown = addcslashes( $path, "\0..\37\177" );
		// Refused entries count too, so a crafted tree can't produce unbounded warnings.
		if ( count( $entries ) + count( $refused ) >= 1000 ) {
			$refused[ $shown ] = 'the backup holds more than 1000 entries, so this and the rest were not restored';

			return false;
		}
		if ( $shown !== $path ) {
			$refused[ $shown ] = 'its name holds control characters';

			return true;
		}
		$stat = @lstat( "$source/$path" );
		if ( ! $stat ) {
			return true;
		}
		$type = $stat['mode'] & 0170000;
		if ( 0040000 !== $type && 0100000 !== $type ) {
			$refused[ $path ] = 'the backup holds a symlink or special file there';

			return true;
		}
		if ( $depth > 16 ) {
			$refused[ $path ] = 'it is nested too deep';

			return true;
		}
		$entries[ $path ] = $stat;
		if ( ! $recurse || 0040000 !== $type ) {
			return true;
		}
		$handle = @opendir( "$source/$path" );
		if ( false === $handle ) {
			return true;
		}
		$more = true;
		while ( $more && false !== ( $name = readdir( $handle ) ) ) {
			if ( '.' === $name || '..' === $name ) {
				continue;
			}
			$more = $this->list_php_conf_backup( $source, "$path/$name", true, $entries, $refused, $depth + 1 );
		}
		closedir( $handle );

		return $more;
	}

	/**
	 * Create a directory or file the site's php config lacks, set the mode of one or remove one, from inside its running php container, where a symlink the container made can't point at the host.
	 *
	 * The step runs as the owner of the parent directory, which must be a real directory (no symlink in its path), so it can't change what that owner couldn't, and a created entry belongs to that owner.
	 *
	 * @param string      $op      'dir', 'file', 'mode' or 'remove' (a file, or an empty directory).
	 * @param string      $path    Path below config/php (/usr/local/etc in the container).
	 * @param string      $mode    Octal permission bits.
	 * @param string|null $content Content of a created file.
	 *
	 * @return bool Whether the mode was set; false when only that failed.
	 * @throws \Exception
	 */
	private function php_container_op( $op, $path, $mode, $content = null ) {

		if ( ! preg_match( '#^(php-fpm\.d|php)(/[^/]+)*$#', $path ) || preg_match( '#(^|/)\.\.?(/|$)|[\x00-\x1f\x7f]#', $path ) || ! preg_match( '/^0[0-7]{3}$/', $mode ) ) {
			throw new \Exception( 'unexpected path or mode' );
		}

		if ( null === $this->php_container_id ) {
			$cwd = getcwd();
			chdir( EE_ROOT_DIR . '/sites/' . $this->site_data['site_url'] );
			$id = trim( EE::launch( \EE_DOCKER::docker_compose_with_custom() . ' ps -q php' )->stdout );
			if ( false !== $cwd ) {
				chdir( $cwd );
			}
			$this->php_container_id = ( '' !== $id && 'running' === \EE_DOCKER::container_status( $id ) ) ? $id : '';
		}
		if ( '' === $this->php_container_id ) {
			throw new \Exception( 'its php container is not running' );
		}

		// Changes into the parent and acts relative to it, so a directory swapped above it afterwards can't redirect the step.
		// dd's conv=excl creates with O_EXCL, so anything put there after the check (a FIFO too) is refused without being opened.
		$script = 'set -e; op=$2; m=$3; p=$1/$4; d=${p%/*}; n=./${p##*/}
cd -P -- "$d" 2>/dev/null && [ "$(pwd -P)" = "$d" ] || exit 3
if [ "$op" = owner ]; then stat -c %u:%g .; exit 0; fi
if [ "$op" = mode ]; then [ ! -L "$n" ] || exit 4; chmod -- "$m" "$n" || exit 5; exit 0; fi
if [ "$op" = remove ]; then if [ -d "$n" ] && [ ! -L "$n" ]; then rmdir -- "$n"; else rm -f -- "$n"; fi; exit 0; fi
[ ! -e "$n" ] && [ ! -L "$n" ] || exit 4
if [ "$op" = dir ]; then mkdir -m "$m" -- "$n"; exit 0; fi
(umask 077; dd of="$n" conv=excl status=none 2>/dev/null) || { if [ -e "$n" ] || [ -L "$n" ]; then exit 4; fi; exit 1; }
chmod -- "$m" "$n" || exit 5';
		$run    = function ( $user, $op, $stdin = null ) use ( $path, $mode, $script ) {
			return EE::launch( sprintf( 'docker exec %s-u %s %s sh -c %s sh /usr/local/etc %s %s %s%s', $stdin ? '-i ' : '', escapeshellarg( $user ), escapeshellarg( $this->php_container_id ), escapeshellarg( $script ), escapeshellarg( $op ), escapeshellarg( $mode ), escapeshellarg( $path ), $stdin ? ' < ' . escapeshellarg( $stdin ) : '' ) );
		};

		$owner = $run( 'root', 'owner' );
		$user  = trim( $owner->stdout );
		if ( 3 === $owner->return_code || ! preg_match( '/^\d+:\d+$/', $user ) ) {
			throw new \Exception( 'a directory above it is not a real directory in its php container' );
		}

		$tmp = null;
		if ( 'file' === $op ) {
			$tmp = tempnam( \EE\Utils\get_temp_dir(), 'ee-php-conf-' );
			if ( false === $tmp || strlen( $content ) !== file_put_contents( $tmp, $content ) ) {
				throw new \Exception( 'could not write a temporary file' );
			}
		}
		$result = $run( $user, $op, $tmp );
		if ( $tmp ) {
			unlink( $tmp );
		}
		switch ( $result->return_code ) {
			case 0:
				return true;
			case 5:
				return false;
			case 3:
				throw new \Exception( 'a directory above it is not a real directory in its php container' );
			case 4:
				throw new \Exception( 'mode' === $op ? 'it is a symlink in its php container' : 'it appeared in its php container while it was restored' );
			default:
				if ( 'remove' === $op ) {
					throw new \Exception( 'could not remove it in its php container' );
				}
				throw new \Exception( 'mode' === $op ? 'could not change it in its php container' : 'it is missing in the site and could not be created in its php container' );
		}
	}

	/**
	 * A backup taken before v4.13.3 brings back a custom.ini without `session.upload_progress.enabled = Off`, so add it
	 * again unless the restored file sets the directive itself. The site reload at the end of the restore applies it.
	 */
	private function keep_session_upload_progress_off() {
		$site_url = $this->site_data['site_url'];
		$file     = EE_ROOT_DIR . '/sites/' . $site_url . '/config/php/php/conf.d/custom.ini';
		$manual   = "Add 'session.upload_progress.enabled = Off' to $file and run: ee site reload $site_url";

		// Not created when missing: PHP can't create a file safely in a directory the site's container can swap.
		if ( is_link( $file ) || ! is_file( $file ) ) {
			EE::warning( "Could not check session.upload_progress in the restored custom.ini: it is missing or not a regular file. $manual" );

			return;
		}

		// The directory is in the site's config volume, which its php container can change: every read and write goes through a checked handle.
		try {
			$dir     = \EE\Site\Utils\site_php_conf_dir( EE_ROOT_DIR . '/sites/' . $site_url );
			$content = \EE\Site\Utils\get_container_file_contents( $file, $dir, 65536 );

			$new_content = \EE\Site\Utils\add_session_upload_progress_off( $content );
			if ( null === $new_content ) {
				return;
			}

			\EE\Site\Utils\put_container_file_contents( $file, $dir, $new_content, $content, 65536 );
		} catch ( \Exception $e ) {
			EE::warning( "Could not turn off session.upload_progress in the restored custom.ini ({$e->getMessage()}). $manual" );

			return;
		}

		EE::log( 'The restored custom.ini did not set session.upload_progress.enabled, so it was set to Off again. Set it to On there only if your app needs it.' );
	}

	/**
	 * Send success callback to EasyEngine Dashboard API after successful backup.
	 *
	 * @param string $ed_api_url     The EasyEngine Dashboard API URL.
	 * @param string $backup_id      The backup ID.
	 * @param string $verify_token   The verification token.
	 * @param array $backup_metadata The backup metadata.
	 *
	 * @return bool True if API request succeeded, false otherwise.
	 */
	private function send_dash_success_callback( $ed_api_url, $backup_id, $verify_token, $backup_metadata ) {
		$endpoint = rtrim( $ed_api_url, '/' ) . '/easydash.easydash.doctype.site_backup.site_backup.on_ee_backup_success';

		// Debug: Log the values being used for callback
		EE::debug( 'Sending success callback with backup_id: ' . $backup_id );

		// Build metadata for the API call - always include all fields
		$metadata = [
			'post_count'    => $this->sanitize_count( $backup_metadata['post_count'] ?? 0 ),
			'theme_count'   => $this->sanitize_count( $backup_metadata['theme_count'] ?? 0 ),
			'user_count'    => $this->sanitize_count( $backup_metadata['user_count'] ?? 0 ),
			'plugin_count'  => $this->sanitize_count( $backup_metadata['plugin_count'] ?? 0 ),
			'wp_version'    => $backup_metadata['wp_version'] ?? '',
			'comment_count' => $this->sanitize_count( $backup_metadata['comment_count'] ?? 0 ),
			'page_count'    => $this->sanitize_count( $backup_metadata['page_count'] ?? 0 ),
			'upload_count'  => $this->sanitize_count( $backup_metadata['upload_count'] ?? 0 ),
			'site_type'     => $backup_metadata['site_type'] ?? 'html',
			'remote_path'   => $backup_metadata['remote_path'] ?? '',
		];

		$payload = [
			'site'     => $this->site_data['site_url'],
			'backup'   => $backup_id,
			'verify'   => $verify_token,
			'metadata' => $metadata,
		];

		EE::debug( 'Payload being sent: ' . json_encode( array_merge( $payload, [ 'verify' => '******' ] ) ) );

		$success = $this->send_dash_request( $endpoint, $payload );

		// A success that actually reached the EasyEngine Dashboard is the terminal callback; a failed
		// attempt is not, so the failure path can still emit the failure callback.
		if ( $success ) {
			$this->dash_callback_sent = true;
		}

		return $success;
	}

	/**
	 * Send failure callback to EasyEngine Dashboard API after failed backup.
	 * Includes error details (message, type, code) for debugging and user feedback.
	 *
	 * @param string $ed_api_url   The EasyEngine Dashboard API URL.
	 * @param string $backup_id    The backup ID.
	 * @param string $verify_token The verification token.
	 */
	private function send_dash_failure_callback( $ed_api_url, $backup_id, $verify_token ) {
		$endpoint = rtrim( $ed_api_url, '/' ) . '/easydash.easydash.doctype.site_backup.site_backup.on_ee_backup_failure';

		$payload = [
			'site'          => $this->site_data['site_url'],
			'backup'        => $backup_id,
			'verify'        => $verify_token,
			'error_message' => $this->dash_error_message ?: 'Unknown error occurred',
			'error_type'    => $this->dash_error_type,
			'error_code'    => $this->dash_error_code,
		];

		EE::debug( 'Sending failure callback with error details: ' . json_encode( [
				'error_message' => $payload['error_message'],
				'error_type'    => $payload['error_type'],
				'error_code'    => $payload['error_code'],
			] ) );

		// Failure is terminal: mark before sending so a concurrent shutdown pass
		// can never emit a second (duplicate) terminal callback.
		$this->dash_callback_sent = true;
		$this->send_dash_request( $endpoint, $payload );
	}

	/**
	 * Send HTTP request to EasyEngine Dashboard API with retry logic for 5xx errors and connection errors.
	 *
	 * @param string $endpoint The API endpoint URL.
	 * @param array $payload   The request payload.
	 *
	 * @return bool True if request succeeded, false otherwise.
	 */
	private function send_dash_request( $endpoint, $payload ) {
		$max_retries  = 3;
		$retry_delay  = 300; // 5 minutes in seconds
		$max_attempts = $max_retries + 1; // 1 initial attempt + 3 retries = 4 total
		$attempt      = 1;

		while ( $attempt <= $max_attempts ) {
			$ch = curl_init( $endpoint );

			curl_setopt( $ch, CURLOPT_RETURNTRANSFER, true );
			curl_setopt( $ch, CURLOPT_POST, true );
			curl_setopt( $ch, CURLOPT_POSTFIELDS, json_encode( $payload ) );
			curl_setopt( $ch, CURLOPT_HTTPHEADER, [
				'Content-Type: application/json',
			] );
			curl_setopt( $ch, CURLOPT_TIMEOUT, 30 );

			$response  = curl_exec( $ch );
			$http_code = curl_getinfo( $ch, CURLINFO_HTTP_CODE );
			$error     = curl_error( $ch );

			curl_close( $ch );

			// Normalize response for safe string concatenation
			$response_text = ( false === $response ) ? 'No response received' : $response;

			// Check if request was successful
			if ( ! $error && $http_code >= 200 && $http_code < 300 ) {
				EE::log( 'EasyEngine Dashboard callback sent successfully.' );
				EE::debug( 'EasyEngine Dashboard response: ' . $response_text );

				return true; // Success
			}

			// Determine if this is a retryable error
			$is_5xx_error        = $http_code >= 500 && $http_code < 600;
			$is_connection_error = ! empty( $error ) || $http_code === 0;
			$should_retry        = ( $is_5xx_error || $is_connection_error ) && $attempt < $max_attempts;

			if ( $should_retry ) {
				// Retry on 5xx errors or connection errors
				if ( $is_5xx_error ) {
					EE::warning( sprintf(
						'EasyEngine Dashboard callback failed with HTTP %d (attempt %d/%d). Retrying in %d seconds...',
						$http_code,
						$attempt,
						$max_attempts,
						$retry_delay
					) );
					EE::debug( 'Response: ' . $response_text );
				} else {
					// Connection error
					$error_message = ! empty( $error ) ? $error : 'No HTTP response received';
					EE::warning( sprintf(
						'EasyEngine Dashboard connection error: %s (attempt %d/%d). Retrying in %d seconds...',
						$error_message,
						$attempt,
						$max_attempts,
						$retry_delay
					) );
				}
				sleep( $retry_delay );
				$attempt ++; // Increment at end of loop iteration
			} else {
				// Either not a retryable error, or we've exhausted all retries
				if ( $error ) {
					// cURL error occurred after all retries (network, DNS, timeout, etc.)
					EE::warning( sprintf(
						'Failed to send callback to EasyEngine Dashboard after %d retries: %s',
						$max_retries,
						$error
					) );
				} elseif ( $is_5xx_error ) {
					// 5xx error after all retries exhausted
					EE::warning( sprintf(
						'EasyEngine Dashboard callback failed after %d retries with HTTP %d. Response: %s',
						$max_retries,
						$http_code,
						$response_text
					) );
				} elseif ( $http_code === 0 ) {
					// No HTTP response received after all retries
					EE::warning( sprintf(
						'EasyEngine Dashboard callback failed after %d retries: No HTTP response received. Response: %s',
						$max_retries,
						$response_text
					) );
				} else {
					// 4xx or other HTTP error codes that shouldn't be retried
					EE::warning( 'EasyEngine Dashboard callback returned HTTP ' . $http_code . '. Response: ' . $response_text );
				}

				return false; // Failure
			}
		}

		return false; // Should never reach here, but return false as fallback
	}

	/**
	 * Sanitize count value for API payload.
	 *
	 * @param mixed $value The value to sanitize.
	 *
	 * @return int The sanitized integer value.
	 */
	private function sanitize_count( $value ) {
		if ( $value === '-' || ! is_numeric( $value ) ) {
			return 0;
		}

		return intval( $value );
	}

	/**
	 * Acquire a global backup lock to ensure only one backup runs at a time.
	 * Uses flock() for atomic, race-condition-free locking.
	 *
	 * This prevents multiple concurrent backups from exhausting system resources
	 * (RAM, CPU, disk I/O, network bandwidth) when triggered simultaneously.
	 *
	 * Note: flock() may not work reliably on NFS or other network filesystems.
	 * EE_BACKUP_DIR should be on a local filesystem for proper lock behavior.
	 *
	 * @return void
	 */
	private function acquire_global_backup_lock() {
		$lock_file = EE_BACKUP_DIR . '/backup-global.lock';
		$max_wait  = 86400; // 24 hours max wait
		$waited    = 0;
		$interval  = 60;    // Check every 60 seconds

		// Ensure backup directory exists
		if ( ! $this->fs->exists( EE_BACKUP_DIR ) ) {
			$this->fs->mkdir( EE_BACKUP_DIR );
		}

		// Open file handle (creates if doesn't exist)
		$this->global_backup_lock_handle = fopen( $lock_file, 'c+' );

		if ( ! $this->global_backup_lock_handle ) {
			$this->capture_error(
				'Cannot create backup lock file',
				self::ERROR_TYPE_FILESYSTEM,
				5002
			);
			EE::error( 'Cannot create backup lock file.' );
		}

		// Try to acquire exclusive lock (non-blocking first to log status)
		while ( ! flock( $this->global_backup_lock_handle, LOCK_EX | LOCK_NB ) ) {
			if ( $waited >= $max_wait ) {
				fclose( $this->global_backup_lock_handle );
				$this->global_backup_lock_handle = null;
				$this->capture_error(
					'Timeout waiting for another backup to complete',
					self::ERROR_TYPE_LOCK,
					5003
				);
				EE::error( 'Timeout waiting for another backup. Try again later.' );
			}

			// Read who has the lock
			rewind( $this->global_backup_lock_handle );
			$lock_info = stream_get_contents( $this->global_backup_lock_handle );

			EE::log( sprintf( 'Another backup in progress (%s). Waiting... (%d/%d sec)',
				trim( $lock_info ) ?: 'unknown', $waited, $max_wait ) );

			sleep( $interval );
			$waited += $interval;
		}

		// Got the lock! Write our info
		ftruncate( $this->global_backup_lock_handle, 0 );
		rewind( $this->global_backup_lock_handle );
		fwrite( $this->global_backup_lock_handle, $this->site_data['site_url'] . ' (PID: ' . getmypid() . ')' );
		fflush( $this->global_backup_lock_handle );

		EE::debug( 'Acquired global backup lock for: ' . $this->site_data['site_url'] );
	}

	/**
	 * Release the global backup lock.
	 * Safe to call multiple times (idempotent).
	 *
	 * @return void
	 */
	public function release_global_backup_lock() {
		if ( $this->global_backup_lock_handle ) {
			flock( $this->global_backup_lock_handle, LOCK_UN );
			fclose( $this->global_backup_lock_handle );
			$this->global_backup_lock_handle = null;
			EE::debug( 'Released global backup lock' );
		}
	}
}
