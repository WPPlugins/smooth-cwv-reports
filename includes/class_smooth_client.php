<?php
namespace SmoothBundle\CWVReports;
defined( 'ABSPATH' ) || exit;
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exceptions are data; messages are escaped with esc_html when rendered by Admin.

class Smooth_Client {
    private const API = 'https://api.smoothbundle.com';

    private static function response( $response ): array {
        if ( is_wp_error( $response ) ) {
            throw new \RuntimeException( __( 'Could not reach Smooth Bundle. Check the connection and retry.', 'smooth-cwv-reports' ) );
        }
        $code = (int) wp_remote_retrieve_response_code( $response );
        $data = json_decode( wp_remote_retrieve_body( $response ), true );
        if ( $code < 200 || $code >= 300 || ! is_array( $data ) || false === ( $data['success'] ?? true ) || ! empty( $data['error'] ) ) {
            throw new \RuntimeException( sprintf(
                /* translators: %d: HTTP response status code. */
                __( 'Smooth Bundle rejected the request (HTTP %d). Check the API key, project permissions and storage quota.', 'smooth-cwv-reports' ), $code ) );
        }
        return isset( $data['data'] ) && is_array( $data['data'] ) ? $data['data'] : $data;
    }

    public static function verify( string $token, string $project ): void {
        if ( '' === $token || '' === $project ) {
            throw new \RuntimeException( __( 'An API key and project ID are required.', 'smooth-cwv-reports' ) );
        }
        $data = self::response( wp_remote_get( self::API . '/projects/' . rawurlencode( $project ), [
            'timeout' => 20, 'redirection' => 0,
            'headers' => [ 'Authorization' => 'Bearer ' . $token, 'Accept' => 'application/json' ],
        ] ) );
        $data = isset( $data['project'] ) && is_array( $data['project'] ) ? $data['project'] : $data;
        $id = (string) ( $data['id'] ?? $data['_id'] ?? $data['project_id'] ?? $data['projectId'] ?? '' );
        if ( $id !== $project ) {
            throw new \RuntimeException( __( 'Smooth Bundle returned a different project. Check the project ID.', 'smooth-cwv-reports' ) );
        }
    }

    public static function request( string $method, string $path, array $body = [], string $token = '' ): array {
        $base = str_starts_with( $path, '/auth/' ) ? 'https://smoothbundle.com/api' : self::API;
        $args = [ 'method' => $method, 'timeout' => 25, 'redirection' => 0, 'headers' => [ 'Accept' => 'application/json', 'Content-Type' => 'application/json' ] ];
        if ( $token ) { $args['headers']['Authorization'] = 'Bearer ' . $token; }
        if ( $body ) { $args['body'] = wp_json_encode( $body ); }
        return self::response( wp_remote_request( $base . $path, $args ) );
    }

    public static function activate( string $token, string $project_id, string $mode = 'account' ): void {
        if ( ! $token || ! $project_id || preg_match( '/[\x00-\x20\x7f]/', $token ) ) {
            throw new \RuntimeException( __( 'Authorization is incomplete. Connect with Smooth Bundle again.', 'smooth-cwv-reports' ) );
        }
        $account = self::request( 'GET', '/status', [], $token );
        $project = self::private_project( $token, $project_id );
        $s = Settings::all();
        $s['connection'] = 'account';
        $s['connection_mode'] = $mode;
        $s['api_key'] = $token;
        $s['project_id'] = $project_id;
        $s['project_name'] = sanitize_text_field( $project['name'] ?? $project_id );
        $s['user_email'] = sanitize_email( $account['user']['email'] ?? $account['email'] ?? '' );
        $s['connected'] = true;
        unset( $s['auto_sync'] );
        update_option( Settings::KEY, $s, false );
        Account::cache( $account, Settings::credentials() );
    }

    /** Never upload until the CWV project is confirmed private, including old connections. */
    public static function private_project( string $token, string $project_id ): array {
        $path = '/projects/' . rawurlencode( $project_id );
        $project = self::request( 'GET', $path, [], $token );
        $project = $project['project'] ?? $project;
        if ( (string) ( $project['id'] ?? $project['_id'] ?? $project['project_id'] ?? $project['projectId'] ?? '' ) !== $project_id
            || 'cwv_pipeline' !== ( $project['type'] ?? $project['project_type'] ?? '' ) ) {
            throw new \RuntimeException( __( 'Select a CWV Pipeline project in Smooth Bundle and try again.', 'smooth-cwv-reports' ) );
        }
        if ( false !== ( $project['isPublic'] ?? null ) ) {
            $updated = self::request( 'PATCH', $path, [ 'isPublic' => false ], $token );
            $updated = $updated['project'] ?? $updated;
            if ( ( $updated['id'] ?? '' ) !== $project_id || false !== ( $updated['isPublic'] ?? null ) ) {
                throw new \RuntimeException( __( 'Smooth Bundle did not confirm a private project. Reconnect and try again.', 'smooth-cwv-reports' ) );
            }
            $project = array_merge( $project, $updated );
        }
        return $project;
    }

    /** Validate the saved connection, then return the private CDN URL for browser navigation. */
    public static function pdf_url( array $file, array $credentials ): string {
        if ( empty( $credentials['connected'] ) || empty( $credentials['api_key'] ) || ( $file['project_id'] ?? '' ) !== $credentials['project_id'] ) {
            throw new \RuntimeException( __( 'This PDF belongs to another Smooth Bundle connection. Sync it to the current project first.', 'smooth-cwv-reports' ) );
        }
        $login = wp_remote_post( 'https://smoothbundle.com/api/auth/login/auto', [
            'timeout' => 25, 'redirection' => 0,
            'headers' => [ 'Content-Type' => 'application/json' ],
            'body' => wp_json_encode( [ 'api_key' => $credentials['api_key'], 'next' => '/panel' ] ),
        ] );
        $session = is_wp_error( $login ) ? null : wp_remote_retrieve_cookie_value( $login, 'sbundle_access_token' );
        if ( is_wp_error( $login ) || 303 !== wp_remote_retrieve_response_code( $login ) || ! is_string( $session ) || ! $session || preg_match( '/[\x00-\x20\x7f]/', $session ) ) {
            throw new \RuntimeException( __( 'Could not log in to Smooth Bundle with the saved API key. Reconnect your account and try again.', 'smooth-cwv-reports' ) );
        }
        $url = self::file_url( $file, $credentials );
        $ready = wp_remote_head( $url, [ 'timeout' => 20, 'redirection' => 0, 'headers' => [ 'Authorization' => 'Bearer ' . $credentials['api_key'] ] ] );
        $code = is_wp_error( $ready ) ? 0 : (int) wp_remote_retrieve_response_code( $ready );
        if ( in_array( $code, [ 202, 404 ], true ) ) {
            throw new \RuntimeException( __( 'Smooth Bundle is still preparing this PDF. Open it again in a moment; the test does not need to be repeated.', 'smooth-cwv-reports' ) );
        }
        if ( 200 !== $code ) { throw new \RuntimeException( __( 'The PDF is temporarily unavailable in Smooth Bundle. Try again later.', 'smooth-cwv-reports' ) ); }
        return $url;
    }

    /** Resolve only report assets owned by the saved connection. */
    private static function file_url( array $file, array $credentials ): string {
        if ( empty( $credentials['connected'] ) || empty( $credentials['api_key'] ) || ( $file['project_id'] ?? '' ) !== $credentials['project_id'] ) {
            throw new \RuntimeException( __( 'This report is stored in Smooth Bundle. Reconnect its original account and project to view it.', 'smooth-cwv-reports' ) );
        }
        $project = self::private_project( $credentials['api_key'], $credentials['project_id'] );
        $owner = $project['ownerSlug'] ?? '';
        $slug = $project['slug'] ?? '';
        if ( ! is_string( $owner ) || ! is_string( $slug ) || ! preg_match( '/^[a-zA-Z0-9_-]+$/D', $owner ) || ! preg_match( '/^[a-zA-Z0-9_-]+$/D', $slug )
            || ! preg_match( '#^cwv-reports/[a-f0-9]{12}/[1-9][0-9]*$#D', $file['path'] ?? '' )
            || ! preg_match( '/^report-[1-9][0-9]*-(mobile|desktop)\.(json|pdf)$/D', $file['filename'] ?? '' ) ) {
            throw new \RuntimeException( __( 'Smooth Bundle returned an invalid report location. Sync the report again.', 'smooth-cwv-reports' ) );
        }
        // Canonical CDN only: no arbitrary URLs and no credential forwarding on redirects.
        $url = 'https://cdn.smoothbundle.com/' . rawurlencode( $owner ) . '/' . rawurlencode( $slug ) . '/' . $file['path'] . '/' . $file['filename'];
        // The browser sends its own Smooth Bundle cookies to the CDN. Do not proxy
        // the bytes through WordPress or put API keys/session tokens in the URL.
        return $url;
    }

    /** Read into request memory only, never into uploads, transients or the database. */
    public static function read_file( array $file, array $credentials ): string {
        $url = self::file_url( $file, $credentials );
        $response = wp_remote_get( $url, [
            'timeout' => 60, 'redirection' => 0, 'limit_response_size' => 24 * 1024 * 1024,
            'headers' => [ 'Authorization' => 'Bearer ' . $credentials['api_key'] ],
        ] );
        $body = is_wp_error( $response ) ? '' : wp_remote_retrieve_body( $response );
        if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) || '' === $body || empty( $file['sha256'] ) || ! hash_equals( $file['sha256'], hash( 'sha256', $body ) ) ) {
            throw new \RuntimeException( __( 'Could not read the verified report file from Smooth Bundle. Check the connection and try again.', 'smooth-cwv-reports' ) );
        }
        return $body;
    }

    /** Upload one file at a time so partial success can be retried independently. */
    public static function upload( string $name, string $contents, string $mime, array $credentials, string $folder ): array {
        $boundary = 'smoothcwv' . wp_generate_password( 24, false, false );
        $body = '';
        // CWV metadata asks Smooth Bundle to create the PDF asynchronously.
        foreach ( [ 'projectId' => $credentials['project_id'], 'path' => $folder, 'protected' => '1', 'force' => '1', 'meta' => wp_json_encode( [ 'cwv' => true ] ) ] as $key => $value ) {
            $body .= '--' . $boundary . "\r\nContent-Disposition: form-data; name=\"$key\"\r\n\r\n" . $value . "\r\n";
        }
        $body .= '--' . $boundary . "\r\nContent-Disposition: form-data; name=\"assets\"; filename=\"" . sanitize_file_name( $name ) . "\"\r\nContent-Type: $mime\r\n\r\n" . $contents . "\r\n--$boundary--\r\n";
        $data = self::response( wp_remote_post( self::API . '/upload/bulk', [
            'timeout' => 60, 'redirection' => 0,
            'headers' => [ 'Authorization' => 'Bearer ' . $credentials['api_key'], 'Accept' => 'application/json', 'Content-Type' => 'multipart/form-data; boundary=' . $boundary ],
            'body' => $body,
        ] ) );
        // A successful HTTP response alone does not confirm an individual upload.
        $asset = self::asset( $data );
        if ( ! $asset ) {
            throw new \RuntimeException( __( 'Smooth Bundle did not confirm an asset ID. The report remains local; retry the sync.', 'smooth-cwv-reports' ) );
        }
        return [ 'asset_id' => $asset, 'project_id' => $credentials['project_id'], 'filename' => $name, 'path' => $folder, 'sha256' => hash( 'sha256', $contents ), 'cwv' => true, 'synced_at' => gmdate( 'c' ) ];
    }

    private static function asset( array $data ): string {
        if ( false === ( $data['success'] ?? true ) || ! empty( $data['error'] ) || ! empty( $data['errors'] ) ) { return ''; }
        foreach ( [ 'asset_id', 'assetId', 'id', '_id', 'uuid' ] as $key ) {
            if ( isset( $data[ $key ] ) && is_scalar( $data[ $key ] ) && '' !== (string) $data[ $key ] ) { return (string) $data[ $key ]; }
        }
        foreach ( [ 'asset', 'assets', 'results', 'uploaded', 'data', 'files', 'items', 'response', 'assetIds', 'asset_ids', 'ids' ] as $key ) {
            if ( isset( $data[ $key ] ) && is_array( $data[ $key ] ) ) {
                $id = self::asset( $data[ $key ] );
                if ( '' !== $id ) { return $id; }
            }
        }
        if ( count( $data ) === 1 && array_key_exists( 0, $data ) ) {
            return is_array( $data[0] ) ? self::asset( $data[0] ) : ( is_scalar( $data[0] ) ? (string) $data[0] : '' );
        }
        return '';
    }
}
