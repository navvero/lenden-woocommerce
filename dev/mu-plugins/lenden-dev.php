<?php
/**
 * Development only (not part of the plugin): inside Docker, "localhost" is the container, so
 * requests to the Lenden dev server on the host machine are connected to host.docker.internal
 * while keeping the localhost address (Lenden builds checkout links from it).
 */
add_action(
	'http_api_curl',
	static function ( $handle ) {
		$host = getenv( 'LENDEN_DEV_HOST' );
		if ( $host && defined( 'CURLOPT_CONNECT_TO' ) ) {
			curl_setopt( $handle, CURLOPT_CONNECT_TO, array( $host . ':host.docker.internal:' . explode( ':', $host )[1] ) );
		}
	}
);
