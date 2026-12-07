<?php

namespace GT3\PhotoVideoGallery;

use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

defined('ABSPATH') OR exit;

class OAuth {
	const NS             = 'gt3-gallery/oauth';
	const ACTION         = 'gt3pg_ai_authorize';
	const CLIENTS_OPTION = 'gt3pg_ai_oauth_clients';
	const GRANTS_META    = 'gt3pg_ai_oauth_grants';
	const REFRESH_PREFIX = 'gt3pg_ai_rt_';
	const ACCESS_PREFIX  = 'gt3pg_ai_at_';
	const CODE_PREFIX    = 'gt3pg_ai_code_';
	const CIMD_PREFIX    = 'gt3pg_ai_cimd_';
	const ACCESS_TTL     = 3600;
	const REFRESH_TTL    = 7776000;
	const CODE_TTL       = 600;
	const MAX_CLIENTS    = 100;
	const SCOPE_READ     = 'galleries:read';
	const SCOPE_WRITE    = 'galleries:write';
	const WRITE_ENABLED  = false;

	private static $instance = null;
	private static $token    = null;
	private static $rejected = false;

	/** @return self */
	public static function instance(){
		if(is_null(static::$instance)) {
			static::$instance = new static();
		}

		return static::$instance;
	}

	private function __construct(){
		add_filter('determine_current_user', array( $this, 'authenticate' ), 30);
		add_action('rest_api_init', array( $this, 'register_routes' ));
		add_filter('rest_post_dispatch', array( $this, 'add_challenge' ), 10, 3);
		add_filter('rest_pre_dispatch', array( $this, 'limit_token' ), 0, 3);
		add_action('parse_request', array( $this, 'well_known' ), 0);
		add_action('admin_post_'.self::ACTION, array( $this, 'authorize' ));
		add_action('admin_post_nopriv_'.self::ACTION, array( $this, 'authorize' ));
	}

	private static function active(){
		return !Abilities::pro_active() && Abilities::is_enabled() && function_exists('wp_register_ability');
	}

	public static function mcp_url(){
		return rest_url(Abilities::SERVER_ID.'/mcp');
	}

	public static function issuer(){
		return untrailingslashit(rest_url(self::NS));
	}

	public static function resource_metadata_url(){
		return rest_url(self::NS.'/protected-resource');
	}

	public static function supported(){
		return false === strpos(self::issuer(), '?');
	}

	public static function scopes(){
		return self::WRITE_ENABLED ? array( self::SCOPE_READ, self::SCOPE_WRITE ) : array( self::SCOPE_READ );
	}

	private static function hash($value){
		return hash('sha256', (string) $value);
	}

	private static function random(){
		return bin2hex(random_bytes(32));
	}

	private function json($data, $status = 200){
		status_header($status);
		header('Content-Type: application/json; charset=utf-8');
		header('Access-Control-Allow-Origin: *');
		header('Cache-Control: no-store');
		echo wp_json_encode($data, JSON_UNESCAPED_SLASHES);
		exit;
	}

	public function resource_metadata(){
		return array(
			'resource'                 => self::mcp_url(),
			'authorization_servers'    => array( self::issuer() ),
			'scopes_supported'         => self::scopes(),
			'bearer_methods_supported' => array( 'header' ),
			'resource_name'            => sprintf('%s: %s', __('GT3 Gallery', 'gt3pg'), get_bloginfo('name')),
		);
	}

	public function server_metadata(){
		return array(
			'issuer'                                         => self::issuer(),
			'authorization_endpoint'                         => admin_url('admin-post.php?action='.self::ACTION),
			'token_endpoint'                                 => rest_url(self::NS.'/token'),
			'registration_endpoint'                          => rest_url(self::NS.'/register'),
			'revocation_endpoint'                            => rest_url(self::NS.'/revoke'),
			'response_types_supported'                       => array( 'code' ),
			'response_modes_supported'                       => array( 'query' ),
			'grant_types_supported'                          => array( 'authorization_code', 'refresh_token' ),
			'code_challenge_methods_supported'               => array( 'S256' ),
			'token_endpoint_auth_methods_supported'          => array( 'none' ),
			'revocation_endpoint_auth_methods_supported'     => array( 'none' ),
			'scopes_supported'                               => self::scopes(),
			'client_id_metadata_document_supported'          => true,
			'authorization_response_iss_parameter_supported' => true,
		);
	}

	public function well_known(){
		if(!self::active() || !self::supported()) {
			return;
		}
		$path = (string) wp_parse_url(isset($_SERVER['REQUEST_URI']) ? wp_unslash($_SERVER['REQUEST_URI']) : '', PHP_URL_PATH);
		$at   = strpos($path, '/.well-known/');
		if(false === $at) {
			return;
		}
		$document = strtok(substr($path, $at + strlen('/.well-known/')), '/');
		if('OPTIONS' === (isset($_SERVER['REQUEST_METHOD']) ? $_SERVER['REQUEST_METHOD'] : '')) {
			header('Access-Control-Allow-Origin: *');
			header('Access-Control-Allow-Headers: *');
			status_header(204);
			exit;
		}
		if('oauth-protected-resource' === $document) {
			$this->json($this->resource_metadata());
		}
		if('oauth-authorization-server' === $document) {
			$this->json($this->server_metadata());
		}
	}

	public function register_routes(){
		if(Abilities::pro_active()) {
			return;
		}
		$routes = array(
			'/protected-resource' => array( 'GET', 'rest_resource_metadata' ),
			'/server'             => array( 'GET', 'rest_server_metadata' ),
			'/register'           => array( 'POST', 'rest_register' ),
			'/token'              => array( 'POST', 'rest_token' ),
			'/revoke'             => array( 'POST', 'rest_revoke' ),
		);
		foreach($routes as $route => $config) {
			register_rest_route(self::NS, $route, array(
				'methods'             => $config[0],
				'callback'            => array( $this, $config[1] ),
				'permission_callback' => '__return_true',
			));
		}
	}

	private function rest_json($data, $status = 200){
		$response = new WP_REST_Response($data, $status);
		$response->header('Cache-Control', 'no-store');
		$response->header('Pragma', 'no-cache');
		$response->header('Access-Control-Allow-Origin', '*');

		return $response;
	}

	private function rest_error($error, $description, $status = 400){
		return $this->rest_json(array( 'error' => $error, 'error_description' => $description ), $status);
	}

	public function rest_resource_metadata(){
		return self::active() ? $this->rest_json($this->resource_metadata()) : $this->rest_error('temporarily_unavailable', 'AI access is turned off on this site.', 503);
	}

	public function rest_server_metadata(){
		return self::active() ? $this->rest_json($this->server_metadata()) : $this->rest_error('temporarily_unavailable', 'AI access is turned off on this site.', 503);
	}

	private static function redirect_uri_allowed($uri){
		if(!is_string($uri) || '' === $uri || strlen($uri) > 2000 || false !== strpos($uri, '#')) {
			return false;
		}
		$parts = wp_parse_url($uri);
		if(!$parts || empty($parts['scheme'])) {
			return false;
		}
		$scheme = strtolower($parts['scheme']);
		if('https' === $scheme) {
			return !empty($parts['host']);
		}
		if('http' === $scheme) {
			return !empty($parts['host']) && in_array(strtolower(trim($parts['host'], '[]')), array( 'localhost', '127.0.0.1', '::1' ), true);
		}

		return (bool) preg_match('/^[a-z][a-z0-9+.\-]*$/', $scheme) && !in_array($scheme, array( 'javascript', 'data', 'vbscript', 'file', 'blob', 'about' ), true);
	}

	public static function is_loopback($host){
		return in_array(trim(strtolower((string) $host), '[]'), array( 'localhost', '127.0.0.1', '::1' ), true);
	}

	private static function redirect_matches($uri, $registered){
		if(in_array($uri, $registered, true)) {
			return true;
		}
		$parts = wp_parse_url($uri);
		if(!$parts || empty($parts['scheme']) || 'http' !== $parts['scheme'] || empty($parts['host'])
		   || !in_array(trim($parts['host'], '[]'), array( 'localhost', '127.0.0.1', '::1' ), true)) {
			return false;
		}
		unset($parts['port']);
		foreach($registered as $candidate) {
			$candidate = wp_parse_url($candidate);
			if(!$candidate) {
				continue;
			}
			unset($candidate['port']);
			if($candidate == $parts) {
				return true;
			}
		}

		return false;
	}

	public function rest_register(WP_REST_Request $request){
		if(!self::active()) {
			return $this->rest_error('temporarily_unavailable', 'AI access is turned off on this site.', 503);
		}
		$uris = $request->get_param('redirect_uris');
		if(!is_array($uris) || !$uris || count($uris) > 10) {
			return $this->rest_error('invalid_redirect_uri', 'redirect_uris must list one to ten addresses.');
		}
		foreach($uris as $uri) {
			if(!self::redirect_uri_allowed($uri)) {
				return $this->rest_error('invalid_redirect_uri', 'Redirect addresses must use https, a loopback http address or an app scheme.');
			}
		}
		$name = sanitize_text_field((string) $request->get_param('client_name'));
		$name = '' === $name ? __('Unnamed app', 'gt3pg') : mb_substr($name, 0, 80);

		$clients = get_option(self::CLIENTS_OPTION, array());
		$clients = is_array($clients) ? $clients : array();
		$id      = 'gt3-'.wp_generate_password(24, false);

		$clients[$id] = array(
			'name'          => $name,
			'redirect_uris' => array_values(array_map('strval', $uris)),
			'created'       => time(),
		);
		if(count($clients) > self::MAX_CLIENTS) {
			$clients = array_slice($clients, -self::MAX_CLIENTS, null, true);
		}
		update_option(self::CLIENTS_OPTION, $clients, false);

		return $this->rest_json(array(
			'client_id'                  => $id,
			'client_id_issued_at'        => $clients[$id]['created'],
			'client_name'                => $name,
			'redirect_uris'              => $clients[$id]['redirect_uris'],
			'grant_types'                => array( 'authorization_code', 'refresh_token' ),
			'response_types'             => array( 'code' ),
			'token_endpoint_auth_method' => 'none',
		), 201);
	}

	public static function client($client_id){
		$client_id = (string) $client_id;
		if('' === $client_id || strlen($client_id) > 500) {
			return null;
		}
		if(0 === strpos($client_id, 'https://')) {
			return self::client_from_document($client_id);
		}
		$clients = get_option(self::CLIENTS_OPTION, array());

		return is_array($clients) && isset($clients[$client_id]) ? array_merge($clients[$client_id], array( 'verified' => false )) : null;
	}

	private static function client_from_document($url){
		$parts = wp_parse_url($url);
		if(empty($parts['host']) || empty($parts['path']) || '/' === $parts['path']) {
			return null;
		}
		$cache_key = self::CIMD_PREFIX.md5($url);
		$cached    = get_transient($cache_key);
		if(is_array($cached)) {
			return $cached;
		}
		$response = wp_safe_remote_get($url, array(
			'timeout'             => 5,
			'redirection'         => 0,
			'limit_response_size' => 10240,
			'headers'             => array( 'Accept' => 'application/json' ),
		));
		if(is_wp_error($response) || 200 !== (int) wp_remote_retrieve_response_code($response)) {
			return null;
		}
		$document = json_decode(wp_remote_retrieve_body($response), true);
		if(!is_array($document) || !isset($document['client_id']) || $document['client_id'] !== $url
		   || empty($document['redirect_uris']) || !is_array($document['redirect_uris'])) {
			return null;
		}
		$uris = array_values(array_filter($document['redirect_uris'], array( __CLASS__, 'redirect_uri_allowed' )));
		if(!$uris) {
			return null;
		}
		$client = array(
			'name'          => isset($document['client_name']) && is_string($document['client_name']) ? mb_substr(sanitize_text_field($document['client_name']), 0, 80) : $parts['host'],
			'redirect_uris' => $uris,
			'created'       => time(),
			'verified'      => true,
		);
		set_transient($cache_key, $client, HOUR_IN_SECONDS);

		return $client;
	}

	private function authorize_url($params){
		return add_query_arg(array_map('rawurlencode', $params), admin_url('admin-post.php?action='.self::ACTION));
	}

	private function redirect_to_client($redirect_uri, $params){
		$params['iss'] = self::issuer();
		$location      = $redirect_uri.(false === strpos($redirect_uri, '?') ? '?' : '&').http_build_query($params, '', '&', PHP_QUERY_RFC3986);
		header('Location: '.$location, true, 302);
		exit;
	}

	public function authorize(){
		if(Abilities::pro_active()) {
			return;
		}
		nocache_headers();
		$source = 'POST' === $_SERVER['REQUEST_METHOD'] ? $_POST : $_GET;
		$params = array();
		foreach(array( 'response_type', 'client_id', 'redirect_uri', 'code_challenge', 'code_challenge_method', 'state', 'scope', 'resource' ) as $key) {
			$params[$key] = isset($source[$key]) ? (string) wp_unslash($source[$key]) : '';
		}

		if(!self::active() || !self::supported()) {
			$this->page_error(__('AI access is turned off on this site.', 'gt3pg'));
		}
		$client = self::client($params['client_id']);
		if(!$client) {
			$this->page_error(__('This app is not registered with the site. Start the connection again from your AI app.', 'gt3pg'));
		}
		if(!self::redirect_matches($params['redirect_uri'], $client['redirect_uris'])) {
			$this->page_error(__('The app sent a return address it did not register. The connection was stopped for your safety.', 'gt3pg'));
		}
		$back = array( 'state' => $params['state'] );
		if('code' !== $params['response_type'] || '' === $params['code_challenge'] || 'S256' !== $params['code_challenge_method']
		   || ('' !== $params['resource'] && untrailingslashit($params['resource']) !== untrailingslashit(self::mcp_url()))) {
			$this->page_error(__('The app sent an incomplete sign-in request. Start the connection again from your AI app.', 'gt3pg'));
		}

		if(!is_user_logged_in()) {
			wp_safe_redirect(wp_login_url($this->authorize_url(array_filter($params, 'strlen'))));
			exit;
		}
		if(!current_user_can('edit_posts')) {
			$this->page_error(__('Your account cannot manage galleries, so it cannot connect an AI app. Sign in with an Editor or Administrator account.', 'gt3pg'), wp_logout_url($this->authorize_url(array_filter($params, 'strlen'))));
		}

		if('POST' !== $_SERVER['REQUEST_METHOD']) {
			$this->page_consent($client, $params);
		}

		check_admin_referer(self::ACTION);
		if(!isset($_POST['decision']) || 'allow' !== $_POST['decision']) {
			$this->redirect_to_client($params['redirect_uri'], $back + array( 'error' => 'access_denied' ));
		}

		$scope = array( self::SCOPE_READ );
		if(self::WRITE_ENABLED && isset($_POST['access']) && 'write' === $_POST['access']) {
			$scope[] = self::SCOPE_WRITE;
		}
		$code = self::random();
		set_transient(self::CODE_PREFIX.self::hash($code), array(
			'client_id'      => $params['client_id'],
			'client_name'    => $client['name'],
			'redirect_uri'   => $params['redirect_uri'],
			'code_challenge' => $params['code_challenge'],
			'user_id'        => get_current_user_id(),
			'scope'          => $scope,
		), self::CODE_TTL);

		$this->redirect_to_client($params['redirect_uri'], $back + array( 'code' => $code ));
	}

	public function rest_token(WP_REST_Request $request){
		if(!self::active()) {
			return $this->rest_error('temporarily_unavailable', 'AI access is turned off on this site.', 503);
		}
		$grant_type = (string) $request->get_param('grant_type');
		$client_id  = (string) $request->get_param('client_id');

		if('authorization_code' === $grant_type) {
			$code     = (string) $request->get_param('code');
			$key      = self::CODE_PREFIX.self::hash($code);
			$data     = '' === $code ? false : get_transient($key);
			$verifier = (string) $request->get_param('code_verifier');
			if(!is_array($data)) {
				return $this->rest_error('invalid_grant', 'The code is invalid or has expired.');
			}
			delete_transient($key);
			if($data['client_id'] !== $client_id || $data['redirect_uri'] !== (string) $request->get_param('redirect_uri')) {
				return $this->rest_error('invalid_grant', 'The code was issued to another app or return address.');
			}
			$challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
			if(strlen($verifier) < 43 || strlen($verifier) > 128 || !hash_equals($data['code_challenge'], $challenge)) {
				return $this->rest_error('invalid_grant', 'The PKCE code verifier does not match.');
			}
			if(!user_can((int) $data['user_id'], 'edit_posts')) {
				return $this->rest_error('invalid_grant', 'The account can no longer manage galleries.');
			}

			return $this->rest_json($this->issue((int) $data['user_id'], $this->create_grant((int) $data['user_id'], $data), $data['scope'], $client_id));
		}

		if('refresh_token' === $grant_type) {
			$refresh = (string) $request->get_param('refresh_token');
			$option  = self::REFRESH_PREFIX.self::hash($refresh);
			$data    = '' === $refresh ? false : get_option($option);
			if(!is_array($data) || $data['expires'] < time() || $data['client_id'] !== $client_id) {
				return $this->rest_error('invalid_grant', 'The refresh token is invalid or has expired.');
			}
			delete_option($option);
			$grant = self::grant((int) $data['user_id'], $data['grant_id']);
			if(!$grant || !user_can((int) $data['user_id'], 'edit_posts')) {
				return $this->rest_error('invalid_grant', 'Access was revoked.');
			}

			return $this->rest_json($this->issue((int) $data['user_id'], $data['grant_id'], $grant['scope'], $client_id));
		}

		return $this->rest_error('unsupported_grant_type', 'Use authorization_code or refresh_token.');
	}

	public function rest_revoke(WP_REST_Request $request){
		$token = (string) $request->get_param('token');
		if('' !== $token) {
			$data = get_option(self::REFRESH_PREFIX.self::hash($token));
			if(!is_array($data)) {
				$data = get_transient(self::ACCESS_PREFIX.self::hash($token));
			}
			if(is_array($data) && isset($data['user_id'], $data['grant_id'])) {
				self::revoke_grant((int) $data['user_id'], $data['grant_id']);
			}
		}

		return $this->rest_json(new \stdClass());
	}

	private function create_grant($user_id, $data){
		$grants = self::grants($user_id);
		$id     = wp_generate_password(16, false);
		$host   = wp_parse_url($data['redirect_uri'], PHP_URL_HOST);

		$grants[$id] = array(
			'client_id'   => $data['client_id'],
			'client_name' => $data['client_name'],
			'host'        => $host ? $host : (string) wp_parse_url($data['redirect_uri'], PHP_URL_SCHEME),
			'scope'       => $data['scope'],
			'created'     => time(),
			'last_used'   => 0,
			'refresh'     => '',
		);
		update_user_meta($user_id, self::GRANTS_META, $grants);

		return $id;
	}

	private function issue($user_id, $grant_id, $scope, $client_id){
		$access  = self::random();
		$refresh = self::random();

		set_transient(self::ACCESS_PREFIX.self::hash($access), array(
			'user_id'  => $user_id,
			'grant_id' => $grant_id,
			'scope'    => $scope,
			'expires'  => time() + self::ACCESS_TTL,
		), self::ACCESS_TTL);

		$grants = self::grants($user_id);
		if(!empty($grants[$grant_id]['refresh'])) {
			delete_option(self::REFRESH_PREFIX.$grants[$grant_id]['refresh']);
		}
		$grants[$grant_id]['refresh']   = self::hash($refresh);
		$grants[$grant_id]['last_used'] = time();
		update_user_meta($user_id, self::GRANTS_META, $grants);

		add_option(self::REFRESH_PREFIX.self::hash($refresh), array(
			'user_id'   => $user_id,
			'grant_id'  => $grant_id,
			'client_id' => $client_id,
			'expires'   => time() + self::REFRESH_TTL,
		), '', false);

		return array(
			'access_token'  => $access,
			'token_type'    => 'Bearer',
			'expires_in'    => self::ACCESS_TTL,
			'refresh_token' => $refresh,
			'scope'         => implode(' ', $scope),
		);
	}

	public static function grants($user_id){
		$grants = get_user_meta($user_id, self::GRANTS_META, true);

		return is_array($grants) ? $grants : array();
	}

	private static function grant($user_id, $grant_id){
		$grants = self::grants($user_id);

		return isset($grants[$grant_id]) ? $grants[$grant_id] : null;
	}

	public static function revoke_grant($user_id, $grant_id){
		$grants = self::grants($user_id);
		if(!isset($grants[$grant_id])) {
			return false;
		}
		if(!empty($grants[$grant_id]['refresh'])) {
			delete_option(self::REFRESH_PREFIX.$grants[$grant_id]['refresh']);
		}
		unset($grants[$grant_id]);
		update_user_meta($user_id, self::GRANTS_META, $grants);

		return true;
	}

	private static function bearer(){
		$header = '';
		if(!empty($_SERVER['HTTP_AUTHORIZATION'])) {
			$header = $_SERVER['HTTP_AUTHORIZATION'];
		} elseif(!empty($_SERVER['REDIRECT_HTTP_AUTHORIZATION'])) {
			$header = $_SERVER['REDIRECT_HTTP_AUTHORIZATION'];
		} elseif(function_exists('getallheaders')) {
			foreach((array) getallheaders() as $name => $value) {
				if('authorization' === strtolower($name)) {
					$header = $value;
				}
			}
		}

		return preg_match('/^Bearer\s+([A-Fa-f0-9]{64})$/', trim((string) $header), $match) ? strtolower($match[1]) : '';
	}

	private static function is_mcp_route($route){
		return (bool) preg_match('#^/'.preg_quote(Abilities::SERVER_ID, '#').'/mcp(/|$)#', (string) $route);
	}

	private static function is_mcp_request(){
		$script = isset($_SERVER['SCRIPT_NAME']) ? wp_normalize_path((string) $_SERVER['SCRIPT_NAME']) : '';
		if('index.php' !== basename($script) || false !== strpos($script, '/wp-admin/') || false !== strpos($script, '/wp-includes/') || is_admin()) {
			return false;
		}
		foreach(array( $_GET, $_POST ) as $source) {
			if(isset($source['rest_route']) && !self::is_mcp_route('/'.ltrim((string) wp_unslash($source['rest_route']), '/'))) {
				return false;
			}
		}
		if(isset($_GET['rest_route']) || isset($_POST['rest_route'])) {
			return true;
		}
		$path = (string) wp_parse_url(isset($_SERVER['REQUEST_URI']) ? wp_unslash($_SERVER['REQUEST_URI']) : '', PHP_URL_PATH);
		$home = untrailingslashit((string) wp_parse_url(home_url(), PHP_URL_PATH));
		if('' !== $home && 0 === strpos($path, $home.'/')) {
			$path = substr($path, strlen($home));
		}
		$prefix = '/'.trim(rest_get_url_prefix(), '/');
		if(0 !== strpos($path, $prefix.'/')) {
			return false;
		}

		return self::is_mcp_route(substr($path, strlen($prefix)));
	}

	public function limit_token($result, $server, $request){
		if(null === self::$token || self::is_mcp_route($request->get_route())) {
			return $result;
		}

		return new WP_Error('rest_forbidden', __('This connection only works with the GT3 Gallery tools.', 'gt3pg'), array( 'status' => 403 ));
	}

	public function authenticate($user_id){
		if($user_id || !self::active() || !self::is_mcp_request()) {
			return $user_id;
		}
		$token = self::bearer();
		if('' === $token) {
			return $user_id;
		}
		$data = get_transient(self::ACCESS_PREFIX.self::hash($token));
		if(!is_array($data) || $data['expires'] < time()) {
			self::$rejected = true;

			return $user_id;
		}
		$grant = self::grant((int) $data['user_id'], $data['grant_id']);
		if(!$grant) {
			self::$rejected = true;

			return $user_id;
		}
		if(time() - (int) $grant['last_used'] > 300) {
			$grants                                 = self::grants((int) $data['user_id']);
			$grants[$data['grant_id']]['last_used'] = time();
			update_user_meta((int) $data['user_id'], self::GRANTS_META, $grants);
		}
		self::$token = array(
			'user_id' => (int) $data['user_id'],
			'scope'   => (array) $data['scope'],
		);

		return (int) $data['user_id'];
	}

	public function add_challenge($response, $server, $request){
		if(!self::active() || !self::supported() || !$response instanceof \WP_HTTP_Response || 401 !== $response->get_status()) {
			return $response;
		}
		if(0 !== strpos($request->get_route(), '/'.Abilities::SERVER_ID.'/mcp')) {
			return $response;
		}
		$response->header('WWW-Authenticate', sprintf(
			'Bearer resource_metadata="%s"%s',
			self::resource_metadata_url(),
			self::$rejected ? ', error="invalid_token"' : ''
		));

		return $response;
	}

	private function page_start($title){
		$icon = get_site_icon_url(64);
		?>
		<!doctype html>
		<html <?php language_attributes(); ?>>
		<head>
			<meta charset="<?php bloginfo('charset'); ?>">
			<meta name="viewport" content="width=device-width, initial-scale=1">
			<meta name="robots" content="noindex, nofollow">
			<title><?php echo esc_html($title); ?></title>
			<style>
				* { box-sizing: border-box; }
				body { margin: 0; min-height: 100vh; display: flex; align-items: center; justify-content: center; padding: 24px; background: #f0f0f1; color: #1e1e1e; font: 15px/1.55 -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Oxygen-Sans, Ubuntu, Cantarell, "Helvetica Neue", sans-serif; }
				.consent { width: 100%; max-width: 440px; background: #fff; border: 1px solid #dcdcde; border-radius: 10px; padding: 32px; }
				.consent__site { display: flex; align-items: center; gap: 10px; color: #50575e; font-size: 14px; margin-bottom: 24px; }
				.consent__site img { width: 28px; height: 28px; border-radius: 6px; }
				h1 { font-size: 21px; line-height: 1.3; font-weight: 600; margin: 0 0 8px; }
				p { margin: 0 0 16px; color: #50575e; }
				.consent__app { padding: 12px 14px; border-radius: 6px; background: #f6f7f7; font-size: 14px; margin-bottom: 20px; }
				.consent__app strong { color: #1e1e1e; }
				.consent__warn { color: #8a6100; font-size: 13px; margin-top: 4px; }
				fieldset { border: 0; padding: 0; margin: 0 0 24px; }
				legend { font-weight: 600; margin-bottom: 8px; padding: 0; }
				label.consent__choice { display: flex; gap: 10px; align-items: flex-start; padding: 12px 14px; border: 1px solid #dcdcde; border-radius: 6px; margin-bottom: 8px; cursor: pointer; }
				label.consent__choice:has(input:checked) { border-color: #3858e9; background: #f0f3fe; }
				label.consent__choice input { margin-top: 4px; }
				label.consent__choice span { display: block; color: #50575e; font-size: 13px; }
				label.consent__choice b { display: block; color: #1e1e1e; font-weight: 600; font-size: 14px; }
				.consent__list { margin: 0 0 24px; padding-left: 20px; color: #50575e; font-size: 14px; }
				.consent__actions { display: flex; gap: 10px; }
				button { flex: 1; padding: 11px 16px; border-radius: 6px; font: inherit; font-weight: 600; cursor: pointer; border: 1px solid #3858e9; }
				button[value="allow"] { background: #3858e9; color: #fff; }
				button[value="deny"] { background: #fff; color: #3858e9; }
				button:focus-visible { outline: 2px solid #1e1e1e; outline-offset: 2px; }
				.consent__account { margin-top: 20px; font-size: 13px; color: #757575; text-align: center; }
				.consent__account a { color: #3858e9; }
			</style>
		</head>
		<body>
		<main class="consent">
			<div class="consent__site">
				<?php if($icon) : ?><img src="<?php echo esc_url($icon); ?>" alt=""><?php endif; ?>
				<span><?php echo esc_html(get_bloginfo('name')); ?></span>
			</div>
		<?php
	}

	private function page_end(){
		?>
		</main>
		</body>
		</html>
		<?php
		exit;
	}

	private function page_error($message, $link = ''){
		status_header(400);
		$this->page_start(__('Connection stopped', 'gt3pg'));
		?>
		<h1><?php esc_html_e('Connection stopped', 'gt3pg'); ?></h1>
		<p><?php echo esc_html($message); ?></p>
		<?php if($link) : ?>
			<p><a href="<?php echo esc_url($link); ?>"><?php esc_html_e('Sign in with another account', 'gt3pg'); ?></a></p>
		<?php endif; ?>
		<?php
		$this->page_end();
	}

	private function page_consent($client, $params){
		$user  = wp_get_current_user();
		$host  = wp_parse_url($params['redirect_uri'], PHP_URL_HOST);
		$host  = $host ? $host : (string) wp_parse_url($params['redirect_uri'], PHP_URL_SCHEME);
		$host  = self::is_loopback($host) ? __('the app on this computer', 'gt3pg') : $host;
		$title = sprintf(__('Connect %s to your galleries', 'gt3pg'), $client['name']);
		$this->page_start($title);
		?>
		<h1><?php echo esc_html($title); ?></h1>
		<p><?php esc_html_e('The app will work with GT3 galleries on this site using your account.', 'gt3pg'); ?></p>
		<div class="consent__app">
			<?php echo wp_kses(sprintf(__('After you allow it, you return to %s.', 'gt3pg'), '<strong>'.esc_html($host).'</strong>'), array( 'strong' => array() )); ?>
			<?php if(empty($client['verified'])) : ?>
				<div class="consent__warn"><?php esc_html_e('The app name was supplied by the app itself. Continue only if you started this connection.', 'gt3pg'); ?></div>
			<?php endif; ?>
		</div>
		<form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
			<input type="hidden" name="action" value="<?php echo esc_attr(self::ACTION); ?>">
			<?php foreach($params as $key => $value) : ?>
				<input type="hidden" name="<?php echo esc_attr($key); ?>" value="<?php echo esc_attr($value); ?>">
			<?php endforeach; ?>
			<?php wp_nonce_field(self::ACTION); ?>
			<?php if(self::WRITE_ENABLED) : ?>
				<fieldset>
					<legend><?php esc_html_e('What can it do?', 'gt3pg'); ?></legend>
					<label class="consent__choice">
						<input type="radio" name="access" value="write" checked>
						<span><b><?php esc_html_e('See and edit galleries', 'gt3pg'); ?></b><?php esc_html_e('Look at photos, write alt text and captions, build and reorder galleries, change layouts. Every change can be undone.', 'gt3pg'); ?></span>
					</label>
					<label class="consent__choice">
						<input type="radio" name="access" value="read">
						<span><b><?php esc_html_e('Only see galleries', 'gt3pg'); ?></b><?php esc_html_e('Look at photos, titles, alt text and captions. Nothing on the site is changed.', 'gt3pg'); ?></span>
					</label>
				</fieldset>
			<?php else : ?>
				<ul class="consent__list">
					<li><?php esc_html_e('See your galleries and their photos', 'gt3pg'); ?></li>
					<li><?php esc_html_e('Read titles, alt text and captions', 'gt3pg'); ?></li>
					<li><?php esc_html_e('Nothing on the site is changed', 'gt3pg'); ?></li>
				</ul>
			<?php endif; ?>
			<div class="consent__actions">
				<button type="submit" name="decision" value="deny"><?php esc_html_e('Cancel', 'gt3pg'); ?></button>
				<button type="submit" name="decision" value="allow"><?php esc_html_e('Allow', 'gt3pg'); ?></button>
			</div>
		</form>
		<p class="consent__account">
			<?php
			echo wp_kses(sprintf(
				__('Signed in as %1$s. <a href="%2$s">Not you?</a>', 'gt3pg'),
				esc_html($user->display_name),
				esc_url(wp_logout_url($this->authorize_url(array_filter($params, 'strlen'))))
			), array( 'a' => array( 'href' => array() ) ));
			?>
		</p>
		<?php
		$this->page_end();
	}
}
