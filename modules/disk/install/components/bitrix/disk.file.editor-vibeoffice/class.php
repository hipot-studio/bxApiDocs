<?php

use Bitrix\Disk\Internals\BaseComponent;
use Bitrix\Disk\Document\Vibeoffice;
use Bitrix\Main\Application;
use Bitrix\Main\Engine\Contract\Controllerable;
use Bitrix\Main\Loader;

if(!defined("B_PROLOG_INCLUDED") || B_PROLOG_INCLUDED!==true)die();

Loader::requireModule('disk');

class CDiskFileEditorVibeofficeComponent extends BaseComponent implements Controllerable
{
	public function configureActions()
	{
		return [];
	}

	protected function processActionDefault()
	{
		$shell = $this->arParams['OPEN_SHELL'] ?? null;
		if (!$shell instanceof Vibeoffice\Open\EntryShell)
		{
			$shell = new Vibeoffice\Open\EntryShell('internal', [], 'view');
		}
		$this->arResult = $shell->prepare(recordActivity: true);
		if (isset($this->arResult['OPEN_SHELL']))
		{
			$this->arResult['SIGN_PLACEHOLDERS_ENABLED'] = $this->isSignPlaceholdersEnabled();
		}
		$this->includeComponentTemplate();
	}

	private function isSignPlaceholdersEnabled(): bool
	{
		$request = Application::getInstance()->getContext()->getRequest();

		return $request->get('signPlaceholders') === 'Y' && Loader::includeModule('sign');
	}
}
