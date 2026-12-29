<?php

/**
 * Cloudflare extension for phpBB.
 * @author Alfredo Ramos <alfredo.ramos@proton.me>
 * @copyright 2026 Alfredo Ramos
 * @license GPL-2.0-only
 */

namespace alfredoramos\cloudflare\event;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use alfredoramos\cloudflare\includes\helper;

class listener implements EventSubscriberInterface
{
	/** @var helper */
	protected $helper;

	/**
	 * Listener constructor.
	 *
	 * @param helper $helper
	 *
	 * @return void
	 */
	public function __construct(helper $helper)
	{
		$this->helper = $helper;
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
			'kernel.controller' => 'account_link'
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

	public function account_link($event): void
	{
		if ($event->getRequest()->attributes->get('_route') === 'phpbb_ucp_oauth_link_account_controller')
		{
			$this->helper->account_link();
		}
	}

	public function login_forms(): void
	{
		$this->helper->login_forms();
	}
}
