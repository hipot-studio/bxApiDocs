<?php
/**
 * Bitrix Framework
 * @package bitrix
 * @subpackage sender
 * @copyright 2001-2017 Bitrix
 */

namespace Bitrix\Sender\Integration\VoxImplant;

use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Config\Option;

use Bitrix\Sender\Transport;

Loc::loadMessages(__FILE__);

/**
 * Class Limiter
 * @package Bitrix\Sender\Integration\VoxImplant
 */
class Limiter implements Transport\iLimiter
{
	private const RING_TIMEOUT = 60;
	private const CALL_TIMEOUT_MARGIN = 30;
	private const MIN_CALL_TIMEOUT = 120;

	/** @var array $parameters Parameters. */
	private $parameters = array();

	private ?int $callTimeout = null;

	private ?string $messageId = null;

	/**
	 * Limiter constructor.
	 */
	public function __construct()
	{
		$this->setParameter('textView', true);
		$this->setParameter('temporaryLimit', true);
	}
	/**
	 * Get max.
	 *
	 * @return integer
	 */
	public function getLimit()
	{
		return Option::get('sender', '~call_limit', 5);
	}

	/**
	 * Get current.
	 *
	 * @return integer
	 */
	public function getCurrent()
	{
		return CallLogTable::getActualCallCount($this->getCallTimeout(), $this->messageId);
	}

	/**
	 * Set expected length of the spoken message, so a call slot is released
	 * even if the call result event never comes.
	 *
	 * @param int $seconds Message duration in seconds.
	 * @return $this
	 */
	public function withCallDuration(int $seconds): self
	{
		$timeout = self::RING_TIMEOUT + max(0, $seconds) + self::CALL_TIMEOUT_MARGIN;
		$this->callTimeout = min(max($timeout, self::MIN_CALL_TIMEOUT), CallLogTable::MAX_CALL_TIMEOUT);

		return $this;
	}

	/**
	 * Set message whose calls are released by the call timeout.
	 *
	 * @param string|null $messageId Message ID.
	 * @return $this
	 */
	public function withMessageId(?string $messageId): self
	{
		$this->messageId = $messageId ?: null;

		return $this;
	}

	public function getMessageId(): ?string
	{
		return $this->messageId;
	}

	public function hasCallTimeout(): bool
	{
		return $this->callTimeout !== null;
	}

	/**
	 * Get seconds after call start when the call slot is considered free.
	 *
	 * @return int
	 */
	public function getCallTimeout(): int
	{
		return $this->callTimeout ?? CallLogTable::MAX_CALL_TIMEOUT;
	}

	/**
	 * Get caption.
	 *
	 * @return string|null
	 */
	public function getCaption()
	{
		return '';
	}

	/**
	 * Get parameter.
	 *
	 * @param string $name Name.
	 * @return mixed|null
	 */
	public function getParameter($name)
	{
		return isset($this->parameters[$name]) ? $this->parameters[$name] : null;
	}

	/**
	 * Set parameter.
	 *
	 * @param string $name Name.
	 * @param mixed $value Value.
	 * @return $this
	 */
	public function setParameter($name, $value)
	{
		$this->parameters[$name] = $value;
		return $this;
	}

	/**
	 * Get unit name.
	 *
	 * @return string
	 */
	public function getUnitName()
	{
		return Loc::getMessage('SENDER_INTEGRATION_CALL_LIMITER_UNIT_NAME');
	}

	/**
	 * Get unit.
	 * Examples:
	 * "14 d" is equals 14 days;
	 * "d" is equals 1 day.
	 *
	 * @return string
	 */
	public function getUnit()
	{
		return null;
	}

	/**
	 * @inheritDoc
	 */
	public function isHidden()
	{
		return false;
	}
}