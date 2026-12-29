<?php

/**
 * Cloudflare extension for phpBB.
 * @license GPL-2.0-only
 */

namespace alfredoramos\cloudflare\tests\includes;

use alfredoramos\cloudflare\captcha\plugins\turnstile;
use alfredoramos\cloudflare\includes\cloudflare;
use alfredoramos\cloudflare\includes\helper;
use alfredoramos\cloudflare\includes\oauth_confirmation;
use phpbb\captcha\factory;
use phpbb\config\config;
use phpbb\language\language;
use phpbb\request\request;
use phpbb\routing\helper as routing_helper;
use phpbb\template\template;

class helper_test extends \phpbb_test_case
{
	public function test_legacy_oauth_start_records_the_verified_provider()
	{
		$config = new config([
			'auth_method' => 'oauth',
			'captcha_plugin' => 'alfredoramos.cloudflare.captcha.turnstile',
			'turnstile_force_login' => 1,
		]);
		$request = $this->createMock(request::class);
		$request->method('variable')->willReturnCallback(static function ($name, $default) {
			return ['login' => 'external', 'oauth_service' => 'stagefixture'][$name] ?? $default;
		});
		$request->method('is_set_post')->with('login')->willReturn(true);

		$captcha = $this->createMock(turnstile::class);
		$captcha->method('has_callback_parameters')->willReturn(false);
		$captcha->expects($this->once())->method('validate')->willReturn(false);
		$factory = $this->createMock(factory::class);
		$factory->method('get_instance')->willReturn($captcha);
		$confirmation = $this->createMock(oauth_confirmation::class);
		$confirmation->expects($this->once())->method('record')->with('stagefixture')->willReturn(true);

		$helper = new helper(
			$config, $request, $this->createMock(language::class), $this->createMock(template::class),
			$this->createMock(routing_helper::class), $factory, $this->createMock(cloudflare::class), $confirmation
		);
		$this->assertSame('', $helper->setup_login_captcha());
	}
}
