<?php

namespace Bitrix\Mail\Controller;

use Bitrix\Mail\Internal\Service\Signature\Image\SignatureImageSendPreparation;
use Bitrix\Main\Application;
use Bitrix\Main\Diag\ExceptionHandler;
use Bitrix\Main\Engine\Controller;
use Bitrix\Main\Engine\InlineAction;
use Bitrix\Main\EventManager;
use Bitrix\Main\HttpApplication;
use Bitrix\Main\HttpContext;
use Bitrix\Main\HttpRequest;
use Bitrix\Main\HttpResponse;
use Bitrix\Main\Text\StringHelper;

abstract class Base extends Controller
{
	protected function tryReleaseReadSession(array $snapshot): bool
	{
		if (static::class !== Signature::class || PHP_SAPI === 'cli')
		{
			return false;
		}

		try
		{
			foreach ([
				HttpApplication::class, HttpContext::class, HttpRequest::class, HttpResponse::class,
				EventManager::class, InlineAction::class, ExceptionHandler::class,
				\Bitrix\Main\Engine\Response\AjaxJson::class, \Bitrix\Main\Web\Json::class,
			] as $class)
			{
				if (!class_exists($class))
				{
					return false;
				}
			}
			if (
				!method_exists($this, 'getCurrentAction')
				|| !method_exists(EventManager::class, 'findEventHandlers')
				|| !defined(HttpApplication::class . '::EVENT_ON_RESPONSE_FINALIZED')
			)
			{
				return false;
			}

			$application = Application::getInstance();
			$manager = EventManager::getInstance();
			$action = $this->getCurrentAction();
			if (
				get_class($application) !== HttpApplication::class
				|| get_class($manager) !== EventManager::class
				|| get_class($action) !== InlineAction::class
				|| $action->getController() !== $this
				|| $action->getName() !== 'getAvailableForSenders'
				|| $this->getScope() !== Controller::SCOPE_AJAX
				|| $this->getErrors() !== []
				|| $action->getErrors() !== []
			)
			{
				return false;
			}
			$context = $application->getContext();
			if (
				get_class($context) !== HttpContext::class
				|| get_class($context->getRequest()) !== HttpRequest::class
				|| get_class($context->getResponse()) !== HttpResponse::class
				|| $this->getRequest() !== $context->getRequest()
				|| $context->getRequest()->getRequestMethod() !== 'POST'
				|| ($snapshot['version'] ?? null) !== 1
				|| ($snapshot['ownerId'] ?? null) !== (int)$this->getCurrentUser()->getId()
				|| !self::isScalarReadSnapshot($snapshot)
				|| session_status() !== PHP_SESSION_ACTIVE
			)
			{
				return false;
			}

			$exceptionHandler = $application->getExceptionHandler();
			if (get_class($exceptionHandler) !== ExceptionHandler::class)
			{
				return false;
			}
			// PHP 8.2 has no getter for the current error handler.
			$errorHandler = set_error_handler(static fn(): bool => false);
			restore_error_handler();
			if ($errorHandler !== [$exceptionHandler, 'handleError'])
			{
				return false;
			}

			if (
				$manager->findEventHandlers('main', Signature::getFullEventName(Controller::EVENT_ON_AFTER_ACTION)) !== []
				|| $manager->findEventHandlers('main', HttpApplication::EVENT_ON_RESPONSE_FINALIZED) !== []
				|| $manager->findEventHandlers('main', 'OnAfterEpilog') !== []
			)
			{
				return false;
			}

			return session_write_close();
		}
		catch (\Throwable)
		{
			return false;
		}
	}

	private static function isScalarReadSnapshot(array $snapshot, int $depth = 0): bool
	{
		if ($depth > 64)
		{
			return false;
		}
		foreach ($snapshot as $key => $value)
		{
			if (\ReflectionReference::fromArrayElement($snapshot, $key) !== null)
			{
				return false;
			}
			if (is_array($value))
			{
				if (!self::isScalarReadSnapshot($value, $depth + 1))
				{
					return false;
				}
			}
			elseif (!is_scalar($value) && $value !== null)
			{
				return false;
			}
		}

		return true;
	}

	protected function sanitize($text)
	{
		$text = preg_replace('/<!--.*?-->/is', '', $text);
		$text = preg_replace('/<script[^>]*>.*?<\/script>/is', '', $text);
		$text = preg_replace('/<title[^>]*>.*?<\/title>/is', '', $text);

		$sanitizer = new \CBXSanitizer();
		$sanitizer->setLevel(\CBXSanitizer::SECURE_LEVEL_LOW);
		$sanitizer->applyDoubleEncode(false);
		$sanitizer->addTags(array('style' => array()));

		return $sanitizer->sanitizeHtml($text);
	}

	protected function sanitizeSignature(string $html): string
	{
		return (new SignatureImageSendPreparation())->sanitizeHtml($html);
	}

	/**
	 * @param array $array
	 * @param int $levels
	 * @param int $currentLevel
	 * @return array
	 */
	protected function convertArrayKeysToUpper(array $array, $levels = 0, $currentLevel = 0)
	{
		$result = [];
		foreach($array as $key => $value)
		{
			if($levels > 0 && is_array($value) && $currentLevel < $levels)
			{
				$currentLevel++;
				$value = $this->convertArrayKeysToUpper($value, $levels, $currentLevel);
				$currentLevel--;
			}
			$result[$this->toUpperCase($key)] = $value;
		}

		return $result;
	}

	/**
	 * @param string $string
	 * @return string
	 */
	protected function toUpperCase($string)
	{
		if(is_numeric($string))
		{
			return $string;
		}

		return mb_strtoupper(StringHelper::camel2snake($string));
	}
}

