<?php

namespace Bitrix\StaffTrack\Trait;

trait Singleton
{
	protected static ?self $instance = null;

	protected function __construct(){}
	public function __wakeup(){}
	protected function __clone(){}

	public static function getInstance(): self
	{
		if (self::$instance === null)
		{
			self::$instance = new self();
		}

		return self::$instance;
	}
}