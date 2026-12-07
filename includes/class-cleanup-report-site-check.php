<?php
/**
 * "Check this site" on a malware cleanup report's edit screen: looks the website up on blocklists, checks its HTTPS
 * certificate and reads the WordPress version it shows. The results only pre-fill answers (blocklist ticks, the SSL
 * follow-up); staff can change every one of them before saving.
 *
 *  - Google Web Risk (Google's commercial Safe Browsing service): needs an API key in wp-config.php,
 *    define( 'CRG_GOOGLE_WEB_RISK_KEY', '…' ); without one it's skipped. Free up to 100,000 lookups a month.
 *  - Domain blocklists queried over DNS: Spamhaus DBL, SURBL and URIBL. No key; free for low volumes.
 *  - HTTPS: whether the site answers over HTTPS with a valid certificate, and when it expires.
 *  - WordPress version: from the generator tag, when the site shows it.
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

class Cleanup_Report_Site_Check {

    /** Last results, stored with the report (shown again on its edit screen). */
    const META = 'crg_site_check';

    /** Checks per person in 10 minutes. */
    const RATE_LIMIT = 20;

    /**
     * DNS blocklists: zone => [ label, blocklist vendor key (Settings › Blocklists), how to read an answer ].
     * Each list answers with a 127.x address when the domain is listed and also uses some to say "query refused".
     */
    const DNS_LISTS = [
        'dbl.spamhaus.org' => [ 'Spamhaus DBL', 'spamhaus' ],
        'multi.surbl.org'  => [ 'SURBL', 'surbl' ],
        'multi.uribl.com'  => [ 'URIBL', 'uribl' ],
    ];

    public static function init() {
        add_action( 'wp_ajax_crg_check_site', [ __CLASS__, 'ajax' ] );
    }

    /** The Web Risk API key from wp-config.php ('' when not set). Never stored or shown. */
    private static function web_risk_key() {
        return defined( 'CRG_GOOGLE_WEB_RISK_KEY' ) ? trim( (string) constant( 'CRG_GOOGLE_WEB_RISK_KEY' ) ) : '';
    }

    /* ------------------------------------------------------------------ AJAX */

    public static function ajax() {
        check_ajax_referer( 'crg_check_site', 'nonce' );
        $post_id = absint( $_POST['post_id'] ?? 0 );
        if ( 'cleanup_report' !== get_post_type( $post_id ) || ! current_user_can( 'edit_post', $post_id ) || Cleanup_Report_Access::locked( $post_id ) ) {
            wp_send_json_error( [ 'message' => __( 'You are not allowed to do this.', 'cleanup-report-generator' ) ], 403 );
        }
        $rate_key = 'crg_sc_rate_' . get_current_user_id();
        $recent   = (int) get_transient( $rate_key );
        if ( $recent >= self::RATE_LIMIT ) {
            wp_send_json_error( [ 'message' => __( 'Too many checks in a short time. Wait a few minutes and try again.', 'cleanup-report-generator' ) ], 429 );
        }
        set_transient( $rate_key, $recent + 1, 10 * MINUTE_IN_SECONDS );

        // The address typed on the screen (it may not be saved yet), else the saved one.
        $url  = esc_url_raw( Cleanup_Report_Admin::normalize_url( sanitize_text_field( wp_unslash( $_POST['site'] ?? '' ) ), true ), [ 'http', 'https' ] );
        $url  = $url ?: (string) get_post_meta( $post_id, 'crg_site_url', true );
        $host = self::host( $url );
        if ( ! $host ) {
            wp_send_json_error( [ 'message' => __( 'Enter the website URL first.', 'cleanup-report-generator' ) ] );
        }
        if ( ! self::public_host( $host ) ) {
            wp_send_json_error( [ 'message' => __( 'This address points to a private or local network, so it can\'t be checked.', 'cleanup-report-generator' ) ] );
        }
        $result = self::run( $host );
        update_post_meta( $post_id, self::META, wp_slash( $result ) );
        wp_send_json_success( $result );
    }

    /* ------------------------------------------------------------------ checks */

    /** All checks for one website. */
    public static function run( $host ) {
        $lists = [ self::web_risk( $host ) ];
        foreach ( array_keys( self::DNS_LISTS ) as $zone ) {
            $lists[] = self::dns_list( $host, $zone );
        }
        return [
            'host'    => $host,
            'checked' => time(),
            'lists'   => $lists,
            'https'   => self::https( $host ),
            'wp'      => self::wordpress_version( $host ),
        ];
    }

    /** One list's result: [ key, label, vendor, status: listed|clean|error|skipped, detail ]. */
    private static function row( $key, $label, $vendor, $status, $detail = '' ) {
        return [ 'key' => $key, 'label' => $label, 'vendor' => $vendor, 'status' => $status, 'detail' => $detail ];
    }

    /** Google Web Risk: is the site's address on Google's malware, phishing or unwanted-software lists? */
    private static function web_risk( $host ) {
        $label = 'Google (Web Risk)';
        $key   = self::web_risk_key();
        if ( '' === $key ) {
            return self::row( 'google', $label, 'google_safebrowsing', 'skipped', __( 'Not checked: no Google Web Risk API key in wp-config.php.', 'cleanup-report-generator' ) );
        }
        $found = [];
        foreach ( [ 'https://' . $host . '/', 'http://' . $host . '/' ] as $uri ) {
            $query = 'threatTypes=MALWARE&threatTypes=SOCIAL_ENGINEERING&threatTypes=UNWANTED_SOFTWARE&uri=' . rawurlencode( $uri ) . '&key=' . rawurlencode( $key );
            $res   = wp_remote_get( 'https://webrisk.googleapis.com/v1/uris:search?' . $query, [ 'timeout' => 8 ] );
            $code  = (int) wp_remote_retrieve_response_code( $res );
            if ( is_wp_error( $res ) || 200 !== $code ) {
                /* translators: %s: HTTP status code or error */
                return self::row( 'google', $label, 'google_safebrowsing', 'error', sprintf( __( 'Google didn\'t answer (%s). Check the API key and that the Web Risk API is enabled.', 'cleanup-report-generator' ), is_wp_error( $res ) ? $res->get_error_message() : $code ) );
            }
            $body  = json_decode( (string) wp_remote_retrieve_body( $res ), true );
            $found = array_merge( $found, (array) ( $body['threat']['threatTypes'] ?? [] ) );
        }
        $found = array_values( array_unique( array_map( 'sanitize_key', $found ) ) );
        $names = [ 'malware' => __( 'malware', 'cleanup-report-generator' ), 'social_engineering' => __( 'phishing', 'cleanup-report-generator' ), 'unwanted_software' => __( 'unwanted software', 'cleanup-report-generator' ) ];
        return $found
            /* translators: %s: threat types, e.g. "malware, phishing" */
            ? self::row( 'google', $label, 'google_safebrowsing', 'listed', sprintf( __( 'Flagged for %s.', 'cleanup-report-generator' ), implode( ', ', array_map( static function ( $t ) use ( $names ) { return $names[ $t ] ?? $t; }, $found ) ) ) )
            : self::row( 'google', $label, 'google_safebrowsing', 'clean' );
    }

    /** A DNS blocklist: is the domain (or its parent domain) listed? */
    private static function dns_list( $host, $zone ) {
        [ $label, $vendor ] = self::DNS_LISTS[ $zone ];
        foreach ( self::domains( $host ) as $domain ) {
            $ips = gethostbynamel( $domain . '.' . $zone );
            if ( ! $ips ) {
                continue; // no answer: not listed
            }
            $answer = self::read_answer( $zone, $ips );
            if ( 'refused' === $answer ) {
                return self::row( $zone, $label, $vendor, 'error', __( 'The list refused the lookup from this server, so it couldn\'t be checked. Check it by hand.', 'cleanup-report-generator' ) );
            }
            if ( $answer ) {
                /* translators: 1: domain, 2: what the list says, e.g. "spam domain" */
                return self::row( $zone, $label, $vendor, 'listed', sprintf( __( '%1$s is listed (%2$s).', 'cleanup-report-generator' ), $domain, $answer ) );
            }
        }
        return self::row( $zone, $label, $vendor, 'clean' );
    }

    /** What a list's 127.x answer means: '' (not listed), 'refused', or a short description of the listing. */
    private static function read_answer( $zone, array $ips ) {
        $out = [];
        foreach ( $ips as $ip ) {
            $last = (int) substr( strrchr( $ip, '.' ), 1 );
            if ( 'dbl.spamhaus.org' === $zone ) {
                if ( 0 === strpos( $ip, '127.255.255.' ) ) {
                    return 'refused'; // 252 typo, 254 public resolver, 255 too many queries
                }
                if ( 0 === strpos( $ip, '127.0.1.' ) ) {
                    $out[] = [ 2 => 'spam domain', 4 => 'phishing domain', 5 => 'malware domain', 6 => 'botnet C&C domain' ][ $last ] ?? 'listed';
                }
            } elseif ( 'multi.surbl.org' === $zone ) {
                if ( 1 === $last ) {
                    return 'refused';
                }
                foreach ( [ 8 => 'phishing', 16 => 'malware', 64 => 'abuse', 128 => 'cracked site' ] as $bit => $name ) {
                    if ( $last & $bit ) {
                        $out[] = $name;
                    }
                }
                $out = $out ?: [ 'listed' ];
            } elseif ( 'multi.uribl.com' === $zone ) {
                if ( 1 === $last ) {
                    return 'refused';
                }
                // 2 black, 8 red: listed. 4 grey (bulk sender, not malicious) is left out.
                foreach ( [ 2 => 'black list', 8 => 'red list' ] as $bit => $name ) {
                    if ( $last & $bit ) {
                        $out[] = $name;
                    }
                }
            }
        }
        return implode( ', ', array_unique( $out ) );
    }

    /** The domains to look up: the host without "www.", then its registered domain if that's different. */
    private static function domains( $host ) {
        $host  = preg_replace( '/^www\./', '', $host );
        $parts = explode( '.', $host );
        // Two-part public suffixes (co.uk, com.au …) keep three labels; a full public-suffix list isn't worth bundling here.
        $keep  = count( $parts ) > 2 && preg_match( '/^(co|com|net|org|gov|edu|ac|ltd|plc|me|or|ne|go)$/', $parts[ count( $parts ) - 2 ] ) ? 3 : 2;
        $base  = implode( '.', array_slice( $parts, -$keep ) );
        return array_values( array_unique( [ $host, $base ] ) );
    }

    /**
     * HTTPS: does the site answer over HTTPS with a valid certificate, and when does it expire? A connection that
     * fails for an unclear reason (timeout, dropped handshake) is "couldn't check", never "no HTTPS": only a refused
     * connection on port 443 means the site has no HTTPS. Each failed attempt is tried once more.
     *
     * @return array [ status ok|invalid|none|error, detail, expires (timestamp), suggest not_required|required|'' ]
     */
    private static function https( $host ) {
        $cert = self::certificate( $host, true ) ?: self::certificate( $host, true );
        if ( $cert ) {
            $expires = (int) ( $cert['validTo_time_t'] ?? 0 );
            $days    = $expires ? (int) floor( ( $expires - time() ) / DAY_IN_SECONDS ) : null;
            $issuer  = (string) ( $cert['issuer']['O'] ?? $cert['issuer']['CN'] ?? '' );
            $detail  = null === $days ? __( 'Valid certificate.', 'cleanup-report-generator' ) : sprintf(
                /* translators: 1: date, 2: number of days, 3: certificate issuer, e.g. ", Let's Encrypt" */
                _n( 'Valid certificate until %1$s (%2$d day left)%3$s.', 'Valid certificate until %1$s (%2$d days left)%3$s.', max( 0, $days ), 'cleanup-report-generator' ),
                wp_date( get_option( 'date_format' ), $expires ),
                max( 0, $days ),
                $issuer ? ', ' . $issuer : ''
            );
            return [ 'status' => 'ok', 'detail' => $detail, 'expires' => $expires, 'suggest' => 'not_required' ];
        }
        $raw = self::certificate( $host, false ) ?: self::certificate( $host, false ); // without checking, to say what's wrong
        if ( $raw ) {
            $expires = (int) ( $raw['validTo_time_t'] ?? 0 );
            $detail  = $expires && $expires < time()
                /* translators: %s: date */
                ? sprintf( __( 'The certificate expired on %s.', 'cleanup-report-generator' ), wp_date( get_option( 'date_format' ), $expires ) )
                : __( 'The certificate isn\'t valid for this address (self-signed, wrong name or incomplete chain).', 'cleanup-report-generator' );
            return [ 'status' => 'invalid', 'detail' => $detail, 'expires' => $expires, 'suggest' => 'required' ];
        }
        // No TLS at all: is port 443 closed (no HTTPS), or did the connection just fail?
        $tcp = @stream_socket_client( 'tcp://' . $host . ':443', $errno, $errstr, 5 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a refused connection is a result here
        if ( $tcp ) {
            fclose( $tcp ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- a network socket, not a file
        } elseif ( 111 === (int) $errno || 61 === (int) $errno || false !== stripos( (string) $errstr, 'refused' ) ) {
            return [ 'status' => 'none', 'detail' => __( 'The site doesn\'t answer over HTTPS.', 'cleanup-report-generator' ), 'expires' => 0, 'suggest' => 'required' ];
        }
        return [ 'status' => 'error', 'detail' => __( 'Couldn\'t complete an HTTPS connection (timeout or dropped connection). Check it by hand.', 'cleanup-report-generator' ), 'expires' => 0, 'suggest' => '' ];
    }

    /** The site's certificate, parsed (openssl_x509_parse), or null; $verify checks the chain and the name. */
    private static function certificate( $host, $verify ) {
        if ( ! function_exists( 'openssl_x509_parse' ) ) {
            return null;
        }
        $context = stream_context_create( [ 'ssl' => [
            'capture_peer_cert' => true,
            'verify_peer'       => $verify,
            'verify_peer_name'  => $verify,
            'peer_name'         => $host,
            'SNI_enabled'       => true,
            'cafile'            => ABSPATH . WPINC . '/certificates/ca-bundle.crt',
        ] ] );
        $socket = @stream_socket_client( 'ssl://' . $host . ':443', $errno, $errstr, 8, STREAM_CLIENT_CONNECT, $context ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a failed handshake is a result here, not an error
        if ( ! $socket ) {
            return null;
        }
        $params = stream_context_get_params( $socket );
        fclose( $socket ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- a network socket, not a file
        $cert = $params['options']['ssl']['peer_certificate'] ?? null;
        return $cert ? ( openssl_x509_parse( $cert ) ?: null ) : null;
    }

    /** The WordPress version the home page shows in its generator tag, or '' when it doesn't show one. */
    private static function wordpress_version( $host ) {
        $res = wp_safe_remote_get( 'https://' . $host . '/', [ 'timeout' => 8, 'limit_response_size' => 512 * KB_IN_BYTES, 'redirection' => 3 ] );
        if ( is_wp_error( $res ) ) {
            $res = wp_safe_remote_get( 'http://' . $host . '/', [ 'timeout' => 8, 'limit_response_size' => 512 * KB_IN_BYTES, 'redirection' => 3 ] );
        }
        $html    = is_wp_error( $res ) ? '' : (string) wp_remote_retrieve_body( $res );
        $version = preg_match( '#<meta[^>]+name=["\']generator["\'][^>]+content=["\']WordPress\s+([0-9][0-9.]*)#i', $html, $m ) ? $m[1] : '';
        $latest  = (string) Cleanup_Report_Plugin_Check::current_wp(); // from WordPress.org (cached), like the plugin check
        return [ 'version' => $version, 'latest' => $latest, 'outdated' => $version && $latest && version_compare( $version, $latest, '<' ) ];
    }

    /* ------------------------------------------------------------------ helpers */

    /** The host of a website address, lowercased, or ''. */
    private static function host( $url ) {
        $host = strtolower( (string) wp_parse_url( (string) $url, PHP_URL_HOST ) );
        return preg_match( '/^[a-z0-9.-]+\.[a-z]{2,}$/', $host ) ? $host : '';
    }

    /** Does the host resolve only to public addresses? (No checks against private or local networks.) */
    private static function public_host( $host ) {
        $ips = gethostbynamel( $host );
        if ( ! $ips ) {
            return true; // doesn't resolve: the checks just find nothing
        }
        foreach ( $ips as $ip ) {
            if ( ! filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ) {
                return false;
            }
        }
        return true;
    }
}
