<?php

namespace Bitrix\Main;

interface EventHandlerInterface
{
	/**
	 * Handles an event.
	 *
	 * @param Event $event
	 * @return EventResult|null
	 */
	public function handle(Event $event): ?EventResult;
}
