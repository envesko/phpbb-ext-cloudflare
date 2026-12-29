<?php

/**
 * Cloudflare extension for phpBB.
 * @author Alfredo Ramos <alfredo.ramos@proton.me>
 * @copyright 2026 Alfredo Ramos
 * @license GPL-2.0-only
 */

namespace alfredoramos\cloudflare\event;

use phpbb\controller\helper as controller_helper;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use alfredoramos\cloudflare\includes\helper;

class listener implements EventSubscriberInterface
{
	/** @var helper */
	protected $helper;
	private controller_helper $controller;

	/**
	 * Listener constructor.
	 *
	 * @param helper $helper
	 * @param controller_helper $controller
	 *
	 * @return void
	 */
	public function __construct(helper $helper, controller_helper $controller)
	{
		$this->helper = $helper;
		$this->controller = $controller;
	}

	/**
	 * Assign functions defined in this class to event listeners in the core.
	 *
	 * @return array
	 */
	static public function getSubscribedEvents()
	{
		return [
			'core.session_ip_after' => 'restore_original_ip',
			'core.adm_page_header_after' => 'acp_global_template_variables',
			'core.login_box_before' => 'login_captcha',
			'core.page_footer' => 'login_forms',
			'kernel.controller' => 'oauth_controller'
		];
	}

	/**
	 * Restore Cloudflare original visitor IP.
	 *
	 * @return void
	 */
	public function restore_original_ip($event): void
	{
		$ip = $this->helper->original_visitor_ip();

		if (!empty($ip))
		{
			$event['ip'] = $ip;
		}
	}

	/**
	 * Assign global template variables for ACP.
	 */
	public function acp_global_template_variables($event): void
	{
		$this->helper->acp_assign_template_variables();
	}

	/**
	 * Setup captcha for login page.
	 */
	public function login_captcha($event): void
	{
		if ($event['admin'])
		{
			return;
		}

		// phpBB skips authentication when this event supplies an error.
		$error = $this->helper->setup_login_captcha();
		if ($error && empty($event['err']))
		{
			$event['err'] = $error;
		}
	}

	public function oauth_controller($event): void
	{
		$route = $event->getRequest()->attributes->get('_route');
		if ($route === 'phpbb_ucp_oauth_login_controller'
			&& $this->helper->challenge_oauth_start($event->getRequest()->attributes->get('oauth_service', '')))
		{
			$event->setController(fn() => $this->controller->render('@alfredoramos_cloudflare/turnstile_external.html'));
		}
		else if ($route === 'phpbb_ucp_oauth_link_account_controller')
		{
			$this->helper->account_link();
		}
	}

	public function login_forms(): void
	{
		$this->helper->login_forms();
	}
}
