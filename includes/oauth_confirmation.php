<?php

/**
 * Cloudflare extension for phpBB.
 * @license GPL-2.0-only
 */

namespace alfredoramos\cloudflare\includes;

use phpbb\db\driver\driver_interface;
use phpbb\user;

class oauth_confirmation
{
	private const LIFETIME = 600;

	private driver_interface $db;
	private user $user;

	public function __construct(driver_interface $db, user $user)
	{
		$this->db = $db;
		$this->user = $user;
	}

	// Reuse phpBB's session-scoped confirmation storage and garbage collection.
	// The provider identifies the pending login, and seed holds its expiry.
	private function identity(string $provider): array
	{
		return [
			'session_id' => $this->user->session_id,
			'confirm_type' => CONFIRM_LOGIN,
			'confirm_id' => substr(hash('sha256', 'turnstile.oauth.' . $provider), 0, 32),
			'code' => 'cfOAuth',
		];
	}

	public function record(string $provider): bool
	{
		if ($provider === '' || empty($this->user->session_id))
		{
			return false;
		}

		$row = $this->identity($provider);
		$this->db->sql_query('DELETE FROM ' . CONFIRM_TABLE . ' WHERE ' . $this->db->sql_build_array('SELECT', $row));
		$row['seed'] = time() + self::LIFETIME;
		$this->db->sql_query('INSERT INTO ' . CONFIRM_TABLE . ' ' . $this->db->sql_build_array('INSERT', $row));
		return (int) $this->db->sql_affectedrows() === 1;
	}

	public function consume(string $provider): bool
	{
		if ($provider === '' || empty($this->user->session_id))
		{
			return false;
		}

		// A single conditional delete allows only one callback to proceed.
		$this->db->sql_query('DELETE FROM ' . CONFIRM_TABLE . '
			WHERE ' . $this->db->sql_build_array('SELECT', $this->identity($provider)) . '
				AND seed > ' . time());
		return (int) $this->db->sql_affectedrows() === 1;
	}
}
