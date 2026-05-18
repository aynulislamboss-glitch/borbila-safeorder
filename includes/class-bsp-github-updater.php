<?php
/**
 * GitHub release based plugin updater.
 *
 * @package Borbila_SafeOrder
 */

defined( 'ABSPATH' ) || exit;

/**
 * Lets WordPress detect updates from a GitHub release asset.
 */
class BSP_GitHub_Updater {

	const CACHE_KEY = 'bsp_github_release_info';

	/**
	 * Registers update hooks.
	 *
	 * @return void
	 */
	public function init() {
		add_filter( 'pre_set_site_transient_update_plugins', array( $this, 'check_for_update' ) );
		add_filter( 'plugins_api', array( $this, 'plugin_info' ), 20, 3 );
		add_action( 'upgrader_process_complete', array( $this, 'clear_cache_after_update' ), 10, 2 );
	}

	/**
	 * Adds update data to the WordPress plugin update transient.
	 *
	 * @param object $transient Update transient.
	 * @return object
	 */
	public function check_for_update( $transient ) {
		if ( ! is_object( $transient ) ) {
			$transient = new stdClass();
		}

		if ( empty( $transient->checked ) || empty( $transient->checked[ BOS_PLUGIN_BASENAME ] ) ) {
			return $transient;
		}

		$release = $this->get_release();

		if ( empty( $release['version'] ) || empty( $release['download_url'] ) ) {
			return $transient;
		}

		if ( version_compare( $release['version'], BOS_VERSION, '<=' ) ) {
			unset( $transient->response[ BOS_PLUGIN_BASENAME ] );
			return $transient;
		}

		$transient->response[ BOS_PLUGIN_BASENAME ] = (object) array(
			'id'           => $this->repo_url(),
			'slug'         => dirname( BOS_PLUGIN_BASENAME ),
			'plugin'       => BOS_PLUGIN_BASENAME,
			'new_version'  => $release['version'],
			'url'          => $release['html_url'],
			'package'      => $release['download_url'],
			'tested'       => defined( 'BOS_WP_TESTED_UP_TO' ) ? BOS_WP_TESTED_UP_TO : '',
			'requires_php' => '7.4',
		);

		return $transient;
	}

	/**
	 * Shows release information in the WordPress plugin details modal.
	 *
	 * @param false|object|array $result Existing result.
	 * @param string             $action API action.
	 * @param object             $args   API args.
	 * @return false|object|array
	 */
	public function plugin_info( $result, $action, $args ) {
		if ( 'plugin_information' !== $action || empty( $args->slug ) || dirname( BOS_PLUGIN_BASENAME ) !== $args->slug ) {
			return $result;
		}

		$release = $this->get_release();

		if ( empty( $release['version'] ) ) {
			return $result;
		}

		return (object) array(
			'name'          => 'Borbila SafeOrder',
			'slug'          => dirname( BOS_PLUGIN_BASENAME ),
			'version'       => $release['version'],
			'author'        => '<a href="https://borbila.com/">Borbila</a>',
			'homepage'      => $this->repo_url(),
			'requires'      => '6.4',
			'requires_php'  => '7.4',
			'tested'        => defined( 'BOS_WP_TESTED_UP_TO' ) ? BOS_WP_TESTED_UP_TO : '',
			'last_updated'  => $release['published_at'],
			'sections'      => array(
				'description' => __( 'Offline WooCommerce fraud protection, incomplete order tracking, analytics, and server-side tracking.', 'borbila-safeorder' ),
				'changelog'   => wp_kses_post( wpautop( $release['body'] ? $release['body'] : __( 'See the GitHub release notes for this version.', 'borbila-safeorder' ) ) ),
			),
			'download_link' => $release['download_url'],
		);
	}

	/**
	 * Clears cached GitHub release information after plugin updates.
	 *
	 * @param WP_Upgrader|null $upgrader Upgrader instance.
	 * @param array            $options  Upgrade options.
	 * @return void
	 */
	public function clear_cache_after_update( $upgrader = null, $options = array() ) {
		unset( $upgrader, $options );

		delete_site_transient( self::CACHE_KEY );
	}

	/**
	 * Gets normalized latest release data.
	 *
	 * @return array
	 */
	private function get_release() {
		$cached = get_site_transient( self::CACHE_KEY );

		if ( is_array( $cached ) ) {
			return $cached;
		}

		$release = $this->fetch_latest_release();
		set_site_transient( self::CACHE_KEY, $release, empty( $release ) ? 15 * MINUTE_IN_SECONDS : 6 * HOUR_IN_SECONDS );

		return $release;
	}

	/**
	 * Fetches the latest public GitHub release.
	 *
	 * @return array
	 */
	private function fetch_latest_release() {
		$response = wp_remote_get(
			sprintf(
				'https://api.github.com/repos/%1$s/%2$s/releases/latest',
				rawurlencode( BOS_GITHUB_OWNER ),
				rawurlencode( BOS_GITHUB_REPO )
			),
			array(
				'timeout' => 12,
				'headers' => array(
					'Accept'     => 'application/vnd.github+json',
					'User-Agent' => 'Borbila-SafeOrder-Pro-Updater',
				),
			)
		);

		if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) ) {
			return array();
		}

		$data = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( ! is_array( $data ) || empty( $data['tag_name'] ) ) {
			return array();
		}

		$download_url = $this->get_asset_download_url( $data );

		if ( ! $download_url ) {
			return array();
		}

		return array(
			'version'      => ltrim( sanitize_text_field( $data['tag_name'] ), 'vV' ),
			'html_url'     => isset( $data['html_url'] ) ? esc_url_raw( $data['html_url'] ) : $this->repo_url(),
			'download_url' => $download_url,
			'published_at' => isset( $data['published_at'] ) ? sanitize_text_field( $data['published_at'] ) : '',
			'body'         => isset( $data['body'] ) ? wp_kses_post( $data['body'] ) : '',
		);
	}

	/**
	 * Finds the configured ZIP asset from release assets.
	 *
	 * @param array $release GitHub release response.
	 * @return string
	 */
	private function get_asset_download_url( $release ) {
		$assets = isset( $release['assets'] ) && is_array( $release['assets'] ) ? $release['assets'] : array();

		foreach ( $assets as $asset ) {
			if ( empty( $asset['name'] ) || empty( $asset['browser_download_url'] ) ) {
				continue;
			}

			if ( BOS_GITHUB_ASSET === $asset['name'] ) {
				return esc_url_raw( $asset['browser_download_url'] );
			}
		}

		return '';
	}

	/**
	 * Gets the GitHub repository URL.
	 *
	 * @return string
	 */
	private function repo_url() {
		return sprintf(
			'https://github.com/%1$s/%2$s',
			rawurlencode( BOS_GITHUB_OWNER ),
			rawurlencode( BOS_GITHUB_REPO )
		);
	}
}
