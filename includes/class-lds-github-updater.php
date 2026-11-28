<?php
/**
 * Updates a plugin from its GitHub releases, through the normal WordPress
 * "update available" flow. Reusable: copy this file into any LDS plugin and
 * construct it with that plugin's file, repo, version and name.
 *
 * To ship an update: bump the version in the plugin header and its version
 * constant, then publish a GitHub release tagged with that number (v0.2.0
 * or 0.2.0). Attach a zip of the plugin folder to the release if you can;
 * otherwise GitHub's source zip is used and the folder is renamed on install.
 *
 * Private repo: define LDS_GITHUB_TOKEN in wp-config.php with a read-only
 * fine-grained token for the repo.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'LDS_GitHub_Updater' ) ) {

	class LDS_GitHub_Updater {

		private $file;
		private $basename;
		private $slug;
		private $repo;
		private $version;
		private $name;

		public function __construct( $file, $repo, $version, $name ) {
			$this->file     = $file;
			$this->basename = plugin_basename( $file );
			$this->slug     = dirname( $this->basename );
			$this->repo     = $repo;
			$this->version  = $version;
			$this->name     = $name;

			add_filter( 'pre_set_site_transient_update_plugins', [ $this, 'check' ] );
			add_filter( 'plugins_api', [ $this, 'info' ], 10, 3 );
			add_filter( 'http_request_args', [ $this, 'auth_download' ], 10, 2 );
			add_filter( 'upgrader_source_selection', [ $this, 'fix_folder' ], 10, 4 );
			add_action( 'upgrader_process_complete', [ $this, 'clear_cache' ], 10, 2 );
		}

		private function cache_key() {
			return 'lds_gh_' . md5( $this->repo );
		}

		private function headers() {
			$h = [ 'Accept' => 'application/vnd.github+json', 'User-Agent' => 'LDS-Updater' ];
			if ( defined( 'LDS_GITHUB_TOKEN' ) && LDS_GITHUB_TOKEN ) {
				$h['Authorization'] = 'Bearer ' . LDS_GITHUB_TOKEN;
			}
			return $h;
		}

		/** Latest release, cached six hours. A failed lookup is cached for one. */
		private function latest() {
			$rel = get_transient( $this->cache_key() );
			if ( false !== $rel ) {
				return $rel ?: null;
			}

			$res = wp_remote_get( "https://api.github.com/repos/{$this->repo}/releases/latest", [ 'headers' => $this->headers(), 'timeout' => 10 ] );
			if ( is_wp_error( $res ) || 200 !== (int) wp_remote_retrieve_response_code( $res ) ) {
				set_transient( $this->cache_key(), '', HOUR_IN_SECONDS );
				return null;
			}

			$rel = json_decode( wp_remote_retrieve_body( $res ), true );
			if ( empty( $rel['tag_name'] ) ) {
				set_transient( $this->cache_key(), '', HOUR_IN_SECONDS );
				return null;
			}

			set_transient( $this->cache_key(), $rel, 6 * HOUR_IN_SECONDS );
			return $rel;
		}

		/** A zip attached to the release wins over GitHub's source zip. */
		private function package_url( array $rel ) {
			foreach ( (array) ( $rel['assets'] ?? [] ) as $asset ) {
				if ( isset( $asset['name'], $asset['url'] ) && '.zip' === substr( $asset['name'], -4 ) ) {
					return $asset['url']; // API url; needs Accept: application/octet-stream.
				}
			}
			return $rel['zipball_url'] ?? '';
		}

		public function check( $transient ) {
			if ( ! is_object( $transient ) || empty( $transient->checked ) ) {
				return $transient;
			}
			$rel = $this->latest();
			if ( ! $rel ) {
				return $transient;
			}
			$new  = ltrim( $rel['tag_name'], 'vV' );
			$item = (object) [
				'id'          => $this->repo,
				'slug'        => $this->slug,
				'plugin'      => $this->basename,
				'new_version' => $new,
				'url'         => "https://github.com/{$this->repo}",
				'package'     => $this->package_url( $rel ),
			];
			if ( version_compare( $new, $this->version, '>' ) ) {
				$transient->response[ $this->basename ] = $item;
			} else {
				$transient->no_update[ $this->basename ] = $item;
			}
			return $transient;
		}

		public function info( $result, $action, $args ) {
			if ( 'plugin_information' !== $action || ( $args->slug ?? '' ) !== $this->slug ) {
				return $result;
			}
			$rel = $this->latest();
			if ( ! $rel ) {
				return $result;
			}
			return (object) [
				'name'          => $this->name,
				'slug'          => $this->slug,
				'version'       => ltrim( $rel['tag_name'], 'vV' ),
				'author'        => 'Limantour Design Studio',
				'homepage'      => "https://github.com/{$this->repo}",
				'last_updated'  => $rel['published_at'] ?? '',
				'sections'      => [ 'changelog' => wp_kses_post( wpautop( (string) ( $rel['body'] ?? '' ) ) ) ],
				'download_link' => $this->package_url( $rel ),
			];
		}

		/** Sends the token, and the right Accept header for release assets. */
		public function auth_download( $args, $url ) {
			// Exact host and path, so the token can never ride along to a URL
			// that merely contains this repo's path somewhere in it.
			$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
			$path = (string) wp_parse_url( $url, PHP_URL_PATH );
			if ( 'https' !== wp_parse_url( $url, PHP_URL_SCHEME ) || 'api.github.com' !== $host || 0 !== strpos( $path, "/repos/{$this->repo}/" ) ) {
				return $args;
			}
			if ( defined( 'LDS_GITHUB_TOKEN' ) && LDS_GITHUB_TOKEN ) {
				$args['headers']['Authorization'] = 'Bearer ' . LDS_GITHUB_TOKEN;
			}
			if ( false !== strpos( $url, '/releases/assets/' ) ) {
				$args['headers']['Accept'] = 'application/octet-stream';
			}
			return $args;
		}

		/**
		 * GitHub's source zip unpacks to "owner-repo-<hash>". Rename it to the
		 * plugin's real folder so WordPress replaces the plugin instead of
		 * installing a second copy.
		 */
		public function fix_folder( $source, $remote_source, $upgrader, $hook_extra = [] ) {
			global $wp_filesystem;

			if ( ( $hook_extra['plugin'] ?? '' ) !== $this->basename || ! $wp_filesystem ) {
				return $source;
			}

			$proper = trailingslashit( $remote_source ) . $this->slug . '/';
			if ( trailingslashit( $source ) === $proper ) {
				return $source;
			}

			if ( $wp_filesystem->move( $source, $proper, true ) ) {
				return $proper;
			}
			return new WP_Error( 'lds_rename_failed', __( 'Could not rename the update folder.', 'lds-ups-live-rates' ) );
		}

		public function clear_cache( $upgrader, $options ) {
			if ( 'update' === ( $options['action'] ?? '' ) && 'plugin' === ( $options['type'] ?? '' ) ) {
				delete_transient( $this->cache_key() );
			}
		}
	}
}
