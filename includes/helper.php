<?php

/**
 * Cloudflare extension for phpBB.
 * @author Alfredo Ramos <alfredo.ramos@proton.me>
 * @copyright 2026 Alfredo Ramos
 * @license GPL-2.0-only
 */

namespace alfredoramos\cloudflare\includes;

use phpbb\config\config;
use phpbb\request\request;
use phpbb\request\request_interface;
use phpbb\language\language;
use phpbb\template\template;
use phpbb\routing\helper as routing_helper;
use phpbb\captcha\factory as captcha_factory;
use alfredoramos\cloudflare\includes\cloudflare as cloudflare_client;
use GuzzleHttp\Exception\ConnectException;
use alfredoramos\cloudflare\captcha\plugins\turnstile;

class helper
{
	use http_trait;

	private ?string $legacy_oauth_error = null;
	private string $link_error = '';
	private oauth_confirmation $oauth_confirmation;

	/** @var config */
	protected config $config;

	/** @var request */
	protected request $request;

	/** @var language */
	protected language $language;

	/** @var template */
	protected template $template;

	/** @var routing_helper */
	protected routing_helper $routing_helper;

	/** @var captcha_factory */
	protected captcha_factory $captcha_factory;

	/** @var cloudflare_client */
	protected cloudflare_client $cloudflare_client;

	/** @var string */
	public const SUPPORT_FAQ = 'https://www.phpbb.com/customise/db/extension/cloudflare/faq';

	/** @var string */
	public const SUPPORT_URL = 'https://www.phpbb.com/customise/db/extension/cloudflare/support';

	/** @var string */
	public const VENDOR_DONATE = 'https://alfredoramos.mx/donate/';

	/**
	 * Helper constructor.
	 *
	 * @param config				$config
	 * @param request				$request
	 * @param language				$language
	 * @param template				$template
	 * @param routing_helper		$routing_helper
	 * @param captcha_factory		$captcha_factory
	 * @param cloudflare_client		$cloudflare_client
	 * @param oauth_confirmation	$oauth_confirmation
	 *
	 * @return void
	 */
	public function __construct(config $config, request $request, language $language, template $template, routing_helper $routing_helper, captcha_factory $captcha_factory, cloudflare_client $cloudflare_client, oauth_confirmation $oauth_confirmation)
	{
		$this->config = $config;
		$this->request = $request;
		$this->language = $language;
		$this->template = $template;
		$this->routing_helper = $routing_helper;
		$this->captcha_factory = $captcha_factory;
		$this->cloudflare_client = $cloudflare_client;
		$this->oauth_confirmation = $oauth_confirmation;
	}

	/**
	 * Validate form fields with given filters.
	 *
	 * @param array $fields		Pair of field name and value
	 * @param array $filters	Filters that will be passed to filter_var_array()
	 * @param array $errors		Array of message errors
	 *
	 * @return bool
	 */
	public function validate(array &$fields = null, array &$filters = null, array &$errors = null): bool
	{
		$fields = $fields ?? [];
		$filters = $filters ?? [];
		$errors = $errors ?? [];

		if (empty($fields) || empty($filters))
		{
			return false;
		}

		// Filter fields
		$data = filter_var_array($fields, $filters, false);

		// Invalid fields helper
		$invalid = [];

		// Validate fields
		foreach ($data as $key => $value)
		{
			// Remove and generate error if field did not pass validation
			// Not using empty() because an empty string can be a valid value
			if (!isset($value) || $value === false)
			{
				$invalid[] = $this->language->lang(strtoupper($key));
				unset($fields[$key]);
			}
		}

		if (!empty($invalid))
		{
			$errors[]['message'] = $this->language->lang(
				'ACP_CLOUDFLARE_VALIDATE_INVALID_FIELDS',
				implode($this->language->lang('COMMA_SEPARATOR'), $invalid)
			);
		}

		// Validation check
		return empty($errors);
	}

	/**
	 * Get Cloudflare original visitor IP.
	 *
	 * @return null|string
	 */
	public function original_visitor_ip(): ?string
	{
		$ip = null;

		if (!empty($this->request->server('HTTP_CF_CONNECTING_IP')))
		{
			$ip = htmlspecialchars_decode($this->request->server('HTTP_CF_CONNECTING_IP'));
		}

		return $ip;
	}

	/**
	 * Sanitize string list.
	 *
	 * @param array $list
	 *
	 * @return array
	 */
	public function sanitize_string_list(array $list = []): array
	{
		$ary = [];

		foreach ($list as $item)
		{
			if (!is_string($item))
			{
				continue;
			}

			$item = filter_var(trim($item), FILTER_SANITIZE_FULL_SPECIAL_CHARS, FILTER_FLAG_EMPTY_STRING_NULL|FILTER_FLAG_STRIP_BACKTICK);

			if (empty($item) || in_array($item, $ary))
			{
				continue;
			}

			$ary[] = $item;
		}

		return $ary;
	}

	/**
	 * Generate UUID v4.
	 *
	 * @return string
	 */
	public function uuid_v4(): string
	{
		$data = random_bytes(16);

		// Set version to 0100
		$data[6] = chr((ord($data[6]) & 0x0f) | 0x40);

		// Set variant to 10
		$data[8] = chr((ord($data[8]) & 0x3f) | 0x80);

		return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
	}

	/**
	 * Generate exponential backoff delay.
	 *
	 * delay = base_delay × 2^(attempt − 1) + jitter
	 *
	 * @param int	$attempt
	 * @param int	$base_ms
	 * @param int	$max_ms
	 *
	 * @return void
	 */
	public function backoff_delay(int $attempt, int $base_ms = 250, int $max_ms = 2500): void {
		// Exponential backoff
		$delay_ms = min($base_ms * (2 ** ($attempt - 1)), $max_ms);

		// Add jitter (±25%)
		$jitter = random_int((int) ($delay_ms * -0.25), (int) ($delay_ms *  0.25));

		usleep(($delay_ms + $jitter) * 1000);
	}

	/**
	 * Generate global template variables for ACP.
	 *
	 * @return void
	 */
	public function acp_assign_template_variables(): void
	{
		$this->language->add_lang(['acp/settings'], 'alfredoramos/cloudflare');

		$this->template->assign_vars([
			'BOARD_URL' => generate_board_url(),
			'CLOUDFLARE_PURGE_CACHE_URL' => $this->routing_helper->route('alfredoramos_cloudflare_purge_cache', [
				'hash' => generate_link_hash('cloudflare_purge_cache')
			]),
			'S_CLOUDFLARE_API' => !empty($this->config->offsetGet('cloudflare_api_token')) &&
				!empty($this->config->offsetGet('cloudflare_zone_id'))
		]);

		foreach ($this->cloudflare_client::PURGE_CACHE_TYPES as $key => $value)
		{
			$this->template->assign_block_vars('CLOUDFLARE_PURGE_CACHE_TYPES', [
				'NAME' => $this->language->lang(sprintf('CLOUDFLARE_PURGE_CACHE_TYPE_%s', strtoupper($value))),
				'VALUE' => $value,
			]);
		}
	}

	private function login_captcha(): ?turnstile
	{
		$service = 'alfredoramos.cloudflare.captcha.turnstile';
		if ((int) $this->config['turnstile_force_login'] !== 1 || $this->config['captcha_plugin'] !== $service)
		{
			return null;
		}

		$captcha = $this->captcha_factory->get_instance($service);
		$captcha->init(CONFIRM_LOGIN);
		return $captcha;
	}

	public function setup_login_captcha(): string
	{
		$captcha = $this->login_captcha();
		if (!$captcha)
		{
			return '';
		}

		$external = $this->request->variable('login', '') === 'external';
		if ($external && $this->config['auth_method'] === 'oauth')
		{
			$provider = $this->request->variable('oauth_service', '', false, request_interface::GET);
			if ($captcha->has_callback_parameters())
			{
				if ($this->request->server('REQUEST_METHOD') !== 'GET'
					|| $this->request->is_set('username') || $this->request->is_set('password')
					|| !$this->oauth_confirmation->consume($provider))
				{
					return $this->language->lang('FORM_INVALID');
				}

				return '';
			}

			// Through 3.3.16, phpBB starts OAuth in login_box() on the same URL.
			if ($provider !== '')
			{
				$this->legacy_oauth_error = $this->verify_oauth_start($captcha, $provider);
				if ($this->legacy_oauth_error === null)
				{
					return '';
				}

				$this->template->assign_var('CAPTCHA_TEMPLATE', $captcha->get_template());
				// login_box() requires a nonempty error to pause authentication even on GET.
				return $this->legacy_oauth_error ?: $this->language->lang('FORM_INVALID');
			}
		}

		$this->template->assign_var('CAPTCHA_TEMPLATE', $captcha->get_template());
		if (!$this->request->is_set_post('login') && !$external)
		{
			return '';
		}

		return $captcha->validate() ?: '';
	}

	// Challenge before the redirect to the provider, on the clean start URL.
	public function challenge_oauth_start(string $provider): bool
	{
		if ($this->config['auth_method'] !== 'oauth' || !($captcha = $this->login_captcha()))
		{
			return false;
		}

		$error = $this->verify_oauth_start($captcha, $provider);
		if ($error === null)
		{
			return false;
		}

		$this->template->assign_vars([
			'CAPTCHA_TEMPLATE' => $captcha->get_template(),
			'LOGIN_ERROR' => $error,
		]);
		return true;
	}

	// Null allows the redirect. An empty string displays the initial challenge.
	private function verify_oauth_start(turnstile $captcha, string $provider): ?string
	{
		if (!$this->request->is_set_post('login'))
		{
			return '';
		}

		$error = $captcha->validate();
		if ($error !== false)
		{
			return $error;
		}

		return $this->oauth_confirmation->record($provider) ? null : $this->language->lang('FORM_INVALID');
	}

	public function account_link(): void
	{
		// The link controller calls the provider directly, outside login_box().
		$this->link_error = $this->setup_login_captcha();
		if ($this->link_error)
		{
			$this->request->overwrite('login', null, request_interface::POST);
		}
	}

	public function login_forms(): void
	{
		if ($this->legacy_oauth_error !== null)
		{
			// The normal password form drops oauth_service from the POST URL.
			$this->template->set_filenames(['body' => '@alfredoramos_cloudflare/turnstile_external.html']);
			$this->template->assign_var('LOGIN_ERROR', $this->legacy_oauth_error);
			return;
		}

		if ($this->link_error)
		{
			$this->template->assign_var('LOGIN_ERROR', $this->link_error);
			return;
		}

		if ((!$this->template->retrieve_var('S_INDEX') && !$this->template->retrieve_var('S_NO_READ_ACCESS'))
			|| $this->template->retrieve_var('S_USER_LOGGED_IN') || $this->template->retrieve_var('S_IS_BOT'))
		{
			return;
		}

		$captcha = $this->login_captcha();
		if ($captcha && !$captcha->has_callback_parameters())
		{
			// Both prosilver inline forms include the redirect fields inside the form.
			$this->template->set_filenames(['turnstile_login' => $captcha->get_template()]);
			$this->template->append_var('S_LOGIN_REDIRECT', $this->template->assign_display('turnstile_login'));
		}
	}

	/**
	 * Check if the domain is protected by Cloudflare.
	 *
	 * @param string $url
	 *
	 * @return bool
	 */
	public function is_domain_protected(string $url = ''): bool
	{
		$url = trim($url);

		if (empty($url))
		{
			return false;
		}

		$parts = parse_url($url);

		if ($parts === false || empty($parts['host']))
		{
			return false;
		}

		if (!preg_match('#^https?://#', $url))
		{
			$url = ($this->config->offsetGet('server_protocol') ?? 'https://') . $url;
		}

		$base_url = $parts['scheme'] . '://' . $parts['host'] . (!empty($parts['port']) ? $parts['port'] : '');
		$trace_url = $base_url . '/cdn-cgi/trace';

		$this->get_client();

		try
		{
			$response = $this->client->request('GET', $base_url);
		}
		catch (ConnectException $ex)
		{
			return false;
		}

		// It is pointless to continue
		if ($response->getStatusCode() !== 200)
		{
			return false;
		}

		$is_protected = (!empty($response->getHeaderLine('Cf-Ray')) || !empty($response->getHeaderLine('Cf-Cache-Status')));

		try
		{
			$response = $this->client->request('GET', $trace_url);
		}
		catch (ConnectException $ex)
		{
			return $is_protected;
		}

		// Rute only exists if protected by Cloudflare
		if ($response->getStatusCode() !== 200)
		{
			return $is_protected;
		}

		return ($is_protected && strtolower($response->getHeaderLine('Server')) === 'cloudflare');
	}
}
