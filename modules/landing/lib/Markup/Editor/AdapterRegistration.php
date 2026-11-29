<?php

namespace Bitrix\Landing\Markup\Editor;

use Bitrix\Main\Event;
use Bitrix\Main\InvalidOperationException;
use Bitrix\VisualEditor\Public\Adapter\AdapterRegistry;

/**
 * Registers the landing.markup adapter on visualeditor:onRegisterEditorAdapters (ADR 3, AC-001).
 *
 * The adapter implements an interface of the visualeditor, so its class is touched only once the
 * retouch editor is available (the module is connected and the flag is enabled): otherwise the handler
 * leaves quietly. A registry that already holds the id keeps its adapter.
 */
final class AdapterRegistration
{
	/** @var \Closure(): bool */
	private \Closure $isAvailable;

	/**
	 * @param callable(): bool|null $isAvailable Whether the retouch editor is available; by default the module
	 * is connected and the flag is enabled.
	 */
	public function __construct(?callable $isAvailable = null)
	{
		$this->isAvailable = $isAvailable
			? \Closure::fromCallable($isAvailable)
			: static fn(): bool => RetouchEditor::isAvailable();
	}

	/**
	 * The handler of the event, as the migration of the events declares it.
	 */
	public static function onRegisterEditorAdapters(Event $event): void
	{
		(new self())->handle($event);
	}

	/**
	 * Puts the adapter into the registry of the event when the module is available.
	 */
	public function handle(Event $event): void
	{
		if (!($this->isAvailable)())
		{
			return;
		}

		$registry = $event->getParameter('registry');
		if (!$registry instanceof AdapterRegistry)
		{
			return;
		}

		try
		{
			$registry->register(MarkupEditorAdapter::ID, new MarkupEditorAdapter());
		}
		catch (InvalidOperationException)
		{
			// the id is held already: the first registration stays
		}
	}
}
