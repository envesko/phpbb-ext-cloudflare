<?php

/**
 * Cloudflare extension for phpBB.
 * @author Alfredo Ramos <alfredo.ramos@proton.me>
 * @copyright 2026 Alfredo Ramos
 * @license GPL-2.0-only
 */

namespace alfredoramos\cloudflare\tests\functional;

use alfredoramos\cloudflare\includes\oauth_confirmation;

/**
 * @group functional
 */
class ucp_test extends \phpbb_functional_test_case
{
	use functional_test_case_trait;

	protected function init(): void {
		$this->add_lang_ext('alfredoramos/cloudflare', 'captcha/turnstile');
	}

	public function test_login_captcha()
	{
		$crawler = self::request('GET', 'ucp.php?mode=login');

		$container = $crawler->filter('.turnstile-container');
		$this->assertSame(1, $container->count());

		$widget = $container->filter('.cf-turnstile');
		$this->assertSame(1, $widget->count());
		$this->assertSame('1x00000000000000000000AA', $widget->attr('data-sitekey'));
		$this->assertSame(1, preg_match('#\A\dx[A-Za-z0-9_-]{22}\z#', $widget->attr('data-sitekey')));
		$this->assertSame('always', $widget->attr('data-appearance'));

		$script = $crawler->filterXPath('//script[contains(@src, "cloudflare.com")]');
		$this->assertSame(1, $script->count());
		$this->assertSame('https://challenges.cloudflare.com/turnstile/v0/api.js', $script->attr('src'));

		$noscript = $container->filter('noscript');
		$this->assertSame(1, $noscript->count());
		$this->assertSame($this->lang('TURNSTILE_NOSCRIPT'), $noscript->filter('div')->text());
	}

	public function test_quick_login_requires_a_token_and_offers_a_retry()
	{
		$crawler = self::request('GET', 'index.php');
		$this->assertSame(1, $crawler->filter('.quick-login .cf-turnstile')->count());
		$form = $crawler->selectButton('login')->form();
		$form['username'] = 'admin';
		$form['password'] = 'adminadmin';

		$crawler = self::submit($form);
		$this->assertStringContainsString($this->lang('TURNSTILE_INCORRECT'), $crawler->text());
		$this->assertSame(1, $crawler->filter('form#login .cf-turnstile')->count());
	}

	public function test_oauth_challenge_precedes_the_callback()
	{
		$this->update_config(['auth_method' => 'oauth']);
		try
		{
			$start_path = method_exists(\phpbb\ucp\controller\oauth::class, 'login')
				? 'app.php/user/oauth/login/stagefixture'
				: 'ucp.php?mode=login&login=external&oauth_service=stagefixture';
			$start = self::request('GET', $start_path);
			$this->assertSame(1, $start->filter('form#login .cf-turnstile')->count());

			// Showing the form alone does not authorise a callback.
			foreach (['code', 'oauth_token'] as $parameter)
			{
				$callback = self::request('GET', 'ucp.php?mode=login&login=external&oauth_service=stagefixture&' . $parameter . '=synthetic');
				$this->assertStringContainsString($this->lang('FORM_INVALID'), $callback->text());
				$this->assertStringNotContainsString($this->lang('LOGIN_ERROR_OAUTH_SERVICE_DOES_NOT_EXIST'), $callback->text());
				$this->assertSame(0, $callback->filter('.cf-turnstile, script[src*="challenges.cloudflare.com"]')->count());
			}
		}
		finally
		{
			$this->update_config(['auth_method' => 'db']);
		}
	}

	public function test_oauth_confirmation_is_scoped_and_single_use()
	{
		$db = $this->get_db();
		$user = $this->createMock(\phpbb\user::class);
		$user->session_id = $session = bin2hex(random_bytes(16));
		$proof = new oauth_confirmation($db, $user);

		$this->assertTrue($proof->record('fixture'));
		$this->assertFalse($proof->consume('other'));
		$user->session_id = bin2hex(random_bytes(16));
		$this->assertFalse($proof->consume('fixture'));
		$user->session_id = $session;
		$this->assertTrue($proof->consume('fixture'));
		$this->assertFalse($proof->consume('fixture'));

		$this->assertTrue($proof->record('fixture'));
		$db->sql_query("UPDATE " . CONFIRM_TABLE . " SET seed = 1 WHERE session_id = '$session'");
		$this->assertFalse($proof->consume('fixture'));
		$db->sql_query("DELETE FROM " . CONFIRM_TABLE . " WHERE session_id = '$session'");
	}

	public function test_register_captcha()
	{
		$crawler = self::request('GET', 'ucp.php?mode=register');
		$form = $crawler->selectButton('agreed')->form();

		$crawler = self::submit($form);
		$container = $crawler->filter('.turnstile-container');
		$this->assertSame(1, $container->count());

		$widget = $container->filter('.cf-turnstile');
		$this->assertSame(1, $widget->count());
		$this->assertSame('1x00000000000000000000AA', $widget->attr('data-sitekey'));
		$this->assertSame(1, preg_match('#\A\dx[A-Za-z0-9_-]{22}\z#', $widget->attr('data-sitekey')));

		$script = $crawler->filterXPath('//script[contains(@src, "cloudflare.com")]');
		$this->assertSame(1, $script->count());
		$this->assertSame('https://challenges.cloudflare.com/turnstile/v0/api.js', $script->attr('src'));

		$noscript = $container->filter('noscript');
		$this->assertSame(1, $noscript->count());
		$this->assertSame($this->lang('TURNSTILE_NOSCRIPT'), $noscript->filter('div')->text());
	}
}
