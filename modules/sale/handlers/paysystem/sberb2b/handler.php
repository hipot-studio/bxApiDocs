<?php

namespace Sale\Handlers\PaySystem;

use Bitrix\Main;
use Bitrix\Main\Config\Feature;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Request;
use Bitrix\Sale\Payment;
use Bitrix\Sale\PaySystem;
use Bitrix\Sale\PaySystem\Polling\Agent;
use Bitrix\Sale\PaySystem\Polling\AgentRegistry;
use Bitrix\Sale\PaySystem\Polling\ExternalPayment;
use Bitrix\Sale\PaySystem\Polling\ExternalPaymentRepository;
use Bitrix\Sale\PaySystem\Polling\IPollable;
use Bitrix\Sale\PaySystem\Polling\PaymentLock;
use Bitrix\Sale\PaySystem\Polling\PollError;
use Bitrix\Sale\PaySystem\SberB2b\FeatureFlag;
use Bitrix\Sale\PaySystem\SberB2b\LinkData;
use Bitrix\Sale\PaySystem\SberB2b\PaymentLink;
use Bitrix\Sale\PaySystem\SberB2b\PaymentPurpose;
use Bitrix\Sale\PaySystem\SberB2b\TransactionProcessor;
use Bitrix\Sale\PriceMaths;
use Bitrix\Sale\Registry;
use Bitrix\Sale\Services\Base\RestrictionInfoCollection;
use Bitrix\Sale\Services\PaySystem\Restrictions\RestrictableServiceHandler;
use Bitrix\Sale\Services\PaySystem\Restrictions\RestrictionCurrencyTrait;
use Bitrix\Seo\Checkout\Services\AccountSberB2b;
use Bitrix\Seo\Checkout\Services\Factory;
use Bitrix\Seo\Checkout\Services\ResponseSberb2b;

/**
 * Sber B2B payment system: registers an SBP B2B payment link and polls its transactions.
 * Sber API is called via seoproxy, which holds the platform certificate and the client tokens
 * obtained through the Sber Business ID sign-in.
 * The link is stored as an external payment and reused while its sum and payee account stay the same.
 * Sber API sends no callbacks for SBP B2B links, so the paid status is detected by polling transactions
 * with the common poll agent.
 */
class SberB2bHandler extends PaySystem\BaseServiceHandler implements IPollable, RestrictableServiceHandler
{
	use RestrictionCurrencyTrait;

	private const LINK_TYPE_REUSABLE = 'reusable';
	private const LINK_LIFETIME_DAYS = 90;
	/** Sber operates on Moscow time; dayLife is a Moscow calendar date. */
	private const SBER_TIMEZONE = 'Europe/Moscow';

	private const CURRENCY_RUB = TransactionProcessor::CURRENCY;
	private const MAX_PAYMENT_SUM = 1000000;
	private const LINK_NAME_MAX_LENGTH = 100;
	private const KOPECKS_IN_RUBLE = 100;

	private const TEMPLATE_LINK = 'template';
	private const TEMPLATE_PAID = 'template_paid';

	public function initiatePay(Payment $payment, ?Request $request = null): PaySystem\ServiceResult
	{
		$result = new PaySystem\ServiceResult();

		if ($payment->isPaid())
		{
			$this->setExtraParams($this->getSumTemplateParams($payment));
			$result->setTemplate($this->showTemplate($payment, self::TEMPLATE_PAID)->getTemplate());

			return $result;
		}

		$validationResult = $this->validatePayment($payment);
		if (!$validationResult->isSuccess())
		{
			return $validationResult;
		}

		// An active pay system keeps issuing links after the feature is turned off without this check.
		if (!$this->isEnabled())
		{
			return $result->addError(new Main\Error(Loc::getMessage('SALE_HPS_SBERB2B_ERROR_NOT_CONNECTED')));
		}

		if ($this->isReauthRequired())
		{
			return $result->addError(new Main\Error(Loc::getMessage('SALE_HPS_SBERB2B_ERROR_REAUTH_REQUIRED')));
		}

		$accountResult = $this->getConnectedAccount();
		if (!$accountResult->isSuccess())
		{
			return $result->addErrors($accountResult->getErrors());
		}

		$linkResult = $this->getPaymentLink(
			$payment,
			$accountResult->getData()['service'],
			$accountResult->getData()['account'],
		);
		if (!$linkResult->isSuccess())
		{
			return $result->addErrors($linkResult->getErrors());
		}

		// The replaced link has paid the payment during the check.
		if (!empty($linkResult->getData()['paid']))
		{
			$this->setExtraParams($this->getSumTemplateParams($payment));
			$result->setTemplate($this->showTemplate($payment, self::TEMPLATE_PAID)->getTemplate());

			return $result;
		}

		/** @var ExternalPayment $link */
		$link = $linkResult->getData()['link'];
		$qrImage = (string)($linkResult->getData()['qrImage'] ?? '');
		if ($qrImage === '')
		{
			$qrImage = $this->generateQr($link->url);
		}

		$this->setExtraParams(
			array_merge(
				$this->getSumTemplateParams($payment),
				[
					'SBERB2B_LINK_URL' => $link->url,
					'SBERB2B_QR_IMAGE' => $qrImage,
					'SBERB2B_EXPIRES_DATE' => Main\Type\Date::createFromTimestamp(
						$link->dateExpire->getTimestamp(),
					)->toString(),
				],
			),
		);

		// No payment URL on purpose: the checkout widget redirects when a URL is present, while the payer
		// should see the QR code and the link on the payment page, as for the other SBP handlers.
		$result->setQr($qrImage);
		$result->setTemplate($this->showTemplate($payment, self::TEMPLATE_LINK)->getTemplate());

		return $result;
	}

	/**
	 * Checks the transactions of the payment link. A new executed transaction that covers the payment sum
	 * is returned as an incoming payment: Service::check() marks the payment as paid and saves the order.
	 * Errors of seo keep their code and are classified by PollError for the poll agent. The check stops
	 * the poll batch with a stop error when the pay system is disabled or the sign-in has expired.
	 */
	public function check(Payment $payment): PaySystem\ServiceResult
	{
		$result = new PaySystem\ServiceResult();

		// The agent and a manual check may run at once: the link is read and saved under the payment lock,
		// so the processed statuses are not emitted twice. A busy lock means the other process is checking.
		$paymentId = (int)$payment->getId();
		if (!$this->lockPaymentLink($paymentId))
		{
			return $result;
		}

		$isMoneyComing = false;
		try
		{
			$result = $this->checkLocked($payment, $result);
			$isMoneyComing = $result->getOperationType() === PaySystem\ServiceResult::MONEY_COMING;

			return $result;
		}
		finally
		{
			// Service::check() saves the paid payment after the return, so the lock is kept until the save is done.
			if ($isMoneyComing)
			{
				$this->holdPaymentLink($paymentId);
			}
			else
			{
				$this->unlockPaymentLink($paymentId);
			}
		}
	}

	private function checkLocked(Payment $payment, PaySystem\ServiceResult $result): PaySystem\ServiceResult
	{
		// The payment object was loaded before the lock: another check has already saved the payment as paid.
		if (!$payment->isPaid() && $this->loadPaidFields($payment) !== null)
		{
			return $result;
		}

		$repository = $this->getRepository();
		$link = $repository->findPollableByPayment((int)$payment->getId());
		if ($link === null)
		{
			return $result;
		}

		// Transaction amounts are in rubles: they cannot pay a payment whose currency was changed after the link
		// was issued.
		if ($payment->getCurrency() !== self::CURRENCY_RUB)
		{
			return $result->addError(new Main\Error(Loc::getMessage('SALE_HPS_SBERB2B_ERROR_CURRENCY')));
		}

		$stopError = $this->getPollStopError();
		if ($stopError !== null)
		{
			return $result->addError($stopError);
		}

		$service = $this->getSberService();
		if ($service === null || !$service->getProfile())
		{
			return $result->addError(new Main\Error(Loc::getMessage('SALE_HPS_SBERB2B_ERROR_NOT_CONNECTED')));
		}

		$listResult = $service->getTransactionList($link->externalId);
		if (!$listResult->isSuccess())
		{
			return $result->addErrors($this->getTransactionListErrors($listResult));
		}

		$transactions = $listResult->getData()['responseEntity']['transactions'] ?? [];
		$processResult = $this->getTransactionProcessor()->process(
			$link,
			is_array($transactions) ? $transactions : [],
			$payment,
		);

		$this->saveCheckedLink($repository, $processResult->link);

		if (!$processResult->isPaid())
		{
			return $result;
		}

		$transaction = $processResult->paidTransaction;
		$status = (string)$transaction['statusInfo']['code'];
		$result->setPsData([
			'PS_STATUS' => 'Y',
			TransactionProcessor::PAID_DOCGUID_FIELD => (string)$transaction['docguid'],
			TransactionProcessor::PAID_STATUS_FIELD => $status,
			'PS_STATUS_DESCRIPTION' => (string)($transaction['statusInfo']['name'] ?? $status),
			'PS_SUM' => (float)($transaction['amount'] ?? 0),
			'PS_CURRENCY' => self::CURRENCY_RUB,
			'PS_RESPONSE_DATE' => new Main\Type\DateTime(),
		]);
		$result->setOperationType(PaySystem\ServiceResult::MONEY_COMING);

		return $result;
	}

	/**
	 * Keeps the paying transaction of a payment found paid by the check, so its next statuses are not taken
	 * for a repeated payment. The paid state is taken from the database, not from the payment object:
	 * Service::check() reports a failed save of the payment as warnings of the order, and the object stays
	 * paid in memory while the stored payment is not.
	 */
	public function applyPollResult(
		ExternalPayment $item,
		Payment $payment,
		Main\Result $checkResult,
	): ExternalPayment
	{
		if (!$checkResult->isSuccess())
		{
			return $item;
		}

		$paidFields = $this->loadPaidFields($payment);
		if ($paidFields === null)
		{
			return $item;
		}

		return $this->getTransactionProcessor()->confirmPaid(
			$item,
			(string)$paidFields[TransactionProcessor::PAID_DOCGUID_FIELD],
			(string)$paidFields[TransactionProcessor::PAID_STATUS_FIELD],
		);
	}

	/**
	 * Reports the expiration of the link for an unpaid payment.
	 */
	public function onExternalPaymentExpired(ExternalPayment $item, ?Payment $payment): void
	{
		$this->getTransactionProcessor()->notifyExpired($item, $payment);
	}

	public function getCurrencyList(): array
	{
		return [self::CURRENCY_RUB];
	}

	public function getRestrictionList(): RestrictionInfoCollection
	{
		$collection = new RestrictionInfoCollection();
		$this->getRestrictionCurrency($collection);

		return $collection;
	}

	/**
	 * @inheritDoc
	 */
	public function getClientType($psMode): string
	{
		return PaySystem\ClientType::B2B;
	}

	/**
	 * The pay system is ready when Sber Business ID is connected and a payee account of the profile is selected.
	 */
	public function isTuned(): bool
	{
		return $this->getConnectedAccount()->isSuccess();
	}

	private function validatePayment(Payment $payment): PaySystem\ServiceResult
	{
		$result = new PaySystem\ServiceResult();

		if ($payment->getCurrency() !== self::CURRENCY_RUB)
		{
			$result->addError(new Main\Error(Loc::getMessage('SALE_HPS_SBERB2B_ERROR_CURRENCY')));
		}

		if ($payment->getSum() > self::MAX_PAYMENT_SUM)
		{
			$result->addError(new Main\Error(Loc::getMessage('SALE_HPS_SBERB2B_ERROR_SUM_LIMIT', [
				'#MAX_SUM#' => PaymentPurpose::formatSum(self::MAX_PAYMENT_SUM),
			])));
		}

		return $result;
	}

	/**
	 * Returns the seo service and the payee account selected by the administrator.
	 * The account must belong to the organization profile received from Sber Business ID.
	 */
	private function getConnectedAccount(): Main\Result
	{
		$result = new Main\Result();

		$service = $this->getSberService();
		$profile = $service?->getProfile();
		if (!$profile)
		{
			return $result->addError(new Main\Error(Loc::getMessage('SALE_HPS_SBERB2B_ERROR_NOT_CONNECTED')));
		}

		$account = (string)$profile['SELECTED_ACCOUNT'];
		$profileAccounts = array_column($profile['ACCOUNTS'], 'NUMBER');
		if ($account === '' || !in_array($account, $profileAccounts, true))
		{
			return $result->addError(new Main\Error(Loc::getMessage('SALE_HPS_SBERB2B_ERROR_ACCOUNT_NOT_SELECTED')));
		}

		return $result->setData([
			'service' => $service,
			'account' => $account,
		]);
	}

	protected function getSberService(): ?AccountSberB2b
	{
		if (!Main\Loader::includeModule('seo'))
		{
			return null;
		}

		try
		{
			/** @var AccountSberB2b $service */
			$service = Factory::createService(AccountSberB2b::TYPE_CODE);
		}
		catch (Main\SystemException $exception)
		{
			PaySystem\Logger::addError(__CLASS__ . ': ' . $exception->getMessage());

			return null;
		}

		return $service;
	}

	protected function isReauthRequired(): bool
	{
		return Main\Loader::includeModule('seo') && AccountSberB2b::isReauthRequired();
	}

	/**
	 * The pay system works while the feature is enabled and the seo module that talks to Sber is installed.
	 */
	protected function isEnabled(): bool
	{
		return Feature::isEnabled(FeatureFlag::class) && Main\Loader::includeModule('seo');
	}

	/**
	 * Returns the error that stops polling of the pay system: Sber is not requested while the pay system is disabled
	 * or the sign-in has expired, and the links stay unchanged until it is resumed.
	 */
	private function getPollStopError(): ?Main\Error
	{
		if (!$this->isEnabled())
		{
			return PollError::stop(Loc::getMessage('SALE_HPS_SBERB2B_ERROR_NOT_CONNECTED'));
		}

		if ($this->isReauthRequired())
		{
			return PollError::stop(
				Loc::getMessage('SALE_HPS_SBERB2B_ERROR_REAUTH_REQUIRED'),
				ResponseSberb2b::ERROR_REAUTH_REQUIRED,
			);
		}

		return null;
	}

	protected function getRepository(): ExternalPaymentRepository
	{
		return new ExternalPaymentRepository();
	}

	protected function getTransactionProcessor(): TransactionProcessor
	{
		return new TransactionProcessor();
	}

	protected function getAgentRegistry(): AgentRegistry
	{
		return new AgentRegistry();
	}

	/**
	 * Saves the link after its transactions are handled. A link closed while Sber was requested,
	 * for example replaced by a new link, keeps its state, so it is not polled again.
	 */
	private function saveCheckedLink(ExternalPaymentRepository $repository, ExternalPayment $link): void
	{
		$stored = $repository->findById((int)$link->id);
		if ($stored === null)
		{
			return;
		}

		if (!$stored->isPollable())
		{
			$link = $link->with(['state' => $stored->state]);
		}

		$saveResult = $repository->save($link);
		if (!$saveResult->isSuccess())
		{
			PaySystem\Logger::addError(__CLASS__ . ': ' . implode('; ', $saveResult->getErrorMessages()));
		}
	}

	/**
	 * Selects or registers the link under a lock by the payment, so parallel calls for one payment
	 * do not register several links.
	 */
	private function getPaymentLink(Payment $payment, AccountSberB2b $service, string $account): Main\Result
	{
		$paymentId = (int)$payment->getId();
		if (!$this->lockPaymentLink($paymentId))
		{
			return (new Main\Result())->addError(new Main\Error(Loc::getMessage('SALE_HPS_SBERB2B_ERROR_LINK_CREATE')));
		}

		try
		{
			return $this->findOrRegisterPaymentLink($payment, $service, $account);
		}
		finally
		{
			$this->unlockPaymentLink($paymentId);
		}
	}

	protected function lockPaymentLink(int $paymentId): bool
	{
		return PaymentLock::acquire($paymentId);
	}

	protected function unlockPaymentLink(int $paymentId): void
	{
		PaymentLock::release($paymentId);
	}

	protected function holdPaymentLink(int $paymentId): void
	{
		PaymentLock::holdUntilShutdown($paymentId);
	}

	/**
	 * @return array|null The stored paying transaction fields of the payment, or null when the stored payment
	 *   is not paid.
	 */
	protected function loadPaidFields(Payment $payment): ?array
	{
		/** @var Payment $paymentClass */
		$paymentClass = Registry::getInstance($payment::getRegistryType())->getPaymentClassName();
		$row = $paymentClass::getList([
			'select' => ['PAID', TransactionProcessor::PAID_DOCGUID_FIELD, TransactionProcessor::PAID_STATUS_FIELD],
			'filter' => [
				'=ID' => (int)$payment->getId(),
			],
			'limit' => 1,
		])->fetch();
		if (!$row || $row['PAID'] !== 'Y')
		{
			return null;
		}

		return [
			TransactionProcessor::PAID_DOCGUID_FIELD => (string)$row[TransactionProcessor::PAID_DOCGUID_FIELD],
			TransactionProcessor::PAID_STATUS_FIELD => (string)$row[TransactionProcessor::PAID_STATUS_FIELD],
		];
	}

	/**
	 * Returns the stored link of the payment, or registers a new one when there is no active link
	 * for the current pay system, sum and payee account. The other pollable links of the payment are closed
	 * after the registration, so only the new link is polled.
	 * A link of this pay system that is replaced is checked first: a payment made by it between the last poll
	 * and the replacement would be lost otherwise. On a failed check no link is registered, so the old one
	 * is checked again by the next call or by the agent.
	 */
	private function findOrRegisterPaymentLink(Payment $payment, AccountSberB2b $service, string $account): Main\Result
	{
		$repository = $this->getRepository();
		$paySystemId = (int)$this->service->getField('ID');

		$activeLink = $repository->findActiveByPayment((int)$payment->getId());
		if (
			$activeLink
			&& $activeLink->paySystemId === $paySystemId
			&& LinkData::getAccount($activeLink) === $account
			&& PriceMaths::roundPrecision($activeLink->sum) === PriceMaths::roundPrecision($payment->getSum())
		)
		{
			return (new Main\Result())->setData(['link' => $activeLink]);
		}

		$replacedLink = $repository->findPollableByPayment((int)$payment->getId());
		if ($replacedLink !== null && $replacedLink->paySystemId === $paySystemId)
		{
			$checkResult = $this->checkReplacedLink($payment);
			if (!$checkResult->isSuccess())
			{
				return $checkResult;
			}

			if ($payment->isPaid())
			{
				return (new Main\Result())->setData(['paid' => true]);
			}
		}

		$result = $this->registerPaymentLink($payment, $service, $account);
		if (!$result->isSuccess())
		{
			return $result;
		}

		/** @var ExternalPayment $link */
		$link = $result->getData()['link'];
		$repository->closeOthersByPayment((int)$payment->getId(), (int)$link->id);

		return $result;
	}

	/**
	 * Checks the replaced link through the pay system, so a found payment is saved as paid at once.
	 * The payment lock is reentrant: the check runs under the lock taken for the link selection.
	 */
	private function checkReplacedLink(Payment $payment): Main\Result
	{
		$result = new Main\Result();

		$checkResult = $this->service->check($payment);
		if (!$checkResult->isSuccess())
		{
			PaySystem\Logger::addError(__CLASS__ . ': ' . implode('; ', $checkResult->getErrorMessages()));

			return $result->addError(new Main\Error(Loc::getMessage('SALE_HPS_SBERB2B_ERROR_LINK_CREATE')));
		}

		return $result;
	}

	private function registerPaymentLink(Payment $payment, AccountSberB2b $service, string $account): Main\Result
	{
		$result = new Main\Result();

		$dateCreate = new Main\Type\DateTime();
		$dateExpire = self::getLinkExpireDate($dateCreate);

		$createResult = $service->createPaymentLink($this->getLinkData($payment, $account, $dateExpire));
		if (!$createResult->isSuccess())
		{
			PaySystem\Logger::addError(__CLASS__ . ': ' . implode('; ', $createResult->getErrorMessages()));

			return $result->addError($this->getLinkCreateError($createResult));
		}

		$paymentLink = PaymentLink::fromResponse($createResult->getData());
		if (!$paymentLink->isActive())
		{
			return $result->addError(new Main\Error(
				Loc::getMessage('SALE_HPS_SBERB2B_ERROR_LINK_NOT_ACTIVE', ['#STATUS#' => $paymentLink->status]),
			));
		}

		$link = new ExternalPayment(
			id: null,
			paymentId: (int)$payment->getId(),
			paySystemId: (int)$this->service->getField('ID'),
			externalId: $paymentLink->id,
			url: $paymentLink->url,
			sum: (float)PriceMaths::roundPrecision($payment->getSum()),
			currency: self::CURRENCY_RUB,
			dateCreate: $dateCreate,
			dateExpire: $dateExpire,
			state: ExternalPayment::STATE_ACTIVE,
			nextCheck: (clone $dateCreate)->add(Agent::UNPAID_INTERVAL . ' seconds'),
			data: [
				LinkData::QRC_ID => $paymentLink->qrcId,
				LinkData::ACCOUNT => $account,
			],
		);

		$saveResult = $this->getRepository()->save($link);
		if (!$saveResult->isSuccess())
		{
			PaySystem\Logger::addError(__CLASS__ . ': ' . implode('; ', $saveResult->getErrorMessages()));

			return $result->addError(new Main\Error(Loc::getMessage('SALE_HPS_SBERB2B_ERROR_LINK_CREATE')));
		}

		$this->getAgentRegistry()->register();

		return $result->setData([
			'link' => $link->with(['id' => (int)$saveResult->getId()]),
			'qrImage' => $paymentLink->qrImageBase64,
		]);
	}

	/**
	 * Keeps the seo error codes and classifies the errors for the poll agent: the rate limit error pauses polling
	 * for the retryAfter delay of Sber (or the default pause without it), the reauthorization error stops
	 * the batch, transport and server errors count as unavailability of the service.
	 *
	 * @return Main\Error[]
	 */
	private function getTransactionListErrors(Main\Result $listResult): array
	{
		$retryAfter = $listResult instanceof ResponseSberb2b ? $listResult->getRetryAfter() : null;

		$errors = [];
		foreach ($listResult->getErrors() as $error)
		{
			$code = $error->getCode();
			$message = $error->getMessage();
			$customData = $error->getCustomData();
			$customData = is_array($customData) ? $customData : null;

			if ($code === ResponseSberb2b::ERROR_RATE_LIMIT)
			{
				$errors[] = PollError::retryAfter($message, $retryAfter ?? 0, $code, $customData);
			}
			elseif ($code === ResponseSberb2b::ERROR_REAUTH_REQUIRED)
			{
				$errors[] = PollError::stop($message, $code, $customData);
			}
			elseif (in_array($code, self::getUnavailableErrors(), true))
			{
				$errors[] = PollError::unavailable($message, $code, $customData);
			}
			else
			{
				$errors[] = $error;
			}
		}

		return $errors;
	}

	/**
	 * Seo errors that mean the service is unavailable rather than a problem of a single link.
	 * Not a class constant: seo classes are resolved only when seo is used.
	 *
	 * @return string[]
	 */
	private static function getUnavailableErrors(): array
	{
		return [
			ResponseSberb2b::ERROR_TRANSPORT,
			ResponseSberb2b::ERROR_SERVER_ERROR,
			ResponseSberb2b::ERROR_EMPTY_RESPONSE,
			ResponseSberb2b::ERROR_NOT_CONFIGURED,
		];
	}

	private function getLinkCreateError(Main\Result $createResult): Main\Error
	{
		foreach ($createResult->getErrors() as $error)
		{
			if ($error->getCode() === ResponseSberb2b::ERROR_REAUTH_REQUIRED)
			{
				return new Main\Error(Loc::getMessage('SALE_HPS_SBERB2B_ERROR_REAUTH_REQUIRED'));
			}
		}

		return new Main\Error(Loc::getMessage('SALE_HPS_SBERB2B_ERROR_LINK_CREATE'));
	}

	private function getLinkData(Payment $payment, string $account, Main\Type\DateTime $dateExpire): array
	{
		$purpose = (new PaymentPurpose())->build($payment);

		$linkData = [
			'linkType' => self::LINK_TYPE_REUSABLE,
			'account' => $account,
			'amount' => $this->toKopecks($payment->getSum()),
			'takeTax' => $purpose['takeTax'],
			'paymentPurpose' => $purpose['purpose'],
			'dayLife' => (new \DateTimeImmutable('@' . $dateExpire->getTimestamp()))
				->setTimezone(new \DateTimeZone(self::SBER_TIMEZONE))
				->format('Y-m-d'),
			'linkName' => $this->getLinkName($payment),
		];

		if ($purpose['takeTax'])
		{
			$linkData['totalTaxAmount'] = (string)$purpose['taxAmount'];
		}

		return $linkData;
	}

	/**
	 * Sber rounds dayLife to a whole Moscow calendar day: the link lives to the end of that day.
	 */
	private static function getLinkExpireDate(Main\Type\DateTime $dateCreate): Main\Type\DateTime
	{
		$moscow = (new \DateTimeImmutable('@' . $dateCreate->getTimestamp()))
			->setTimezone(new \DateTimeZone(self::SBER_TIMEZONE))
			->modify('+' . self::LINK_LIFETIME_DAYS . ' days')
			->setTime(23, 59, 59)
		;

		return Main\Type\DateTime::createFromTimestamp($moscow->getTimestamp());
	}

	/**
	 * Document name shown to the payer: the numero sign and the payment number.
	 * Sber accepts printable ASCII, basic Cyrillic letters (without YO) and the numero sign only.
	 */
	private function getLinkName(Payment $payment): string
	{
		$number = str_replace(
			["\u{0401}", "\u{0451}"],
			["\u{0415}", "\u{0435}"],
			(string)$payment->getField('ACCOUNT_NUMBER'),
		);
		$name = "\u{2116}" . $number;
		$name = preg_replace('/[^\x{0020}-\x{007E}\x{0410}-\x{044F}\x{2116}]/u', '', $name);

		return mb_substr($name, 0, self::LINK_NAME_MAX_LENGTH);
	}

	private function toKopecks(float $sum): string
	{
		return (string)(int)round($sum * self::KOPECKS_IN_RUBLE);
	}

	private function generateQr(string $url): string
	{
		// GD is optional on supported installations: without it the page shows the link only.
		if (!function_exists('imagecreatetruecolor'))
		{
			return '';
		}

		$image = (new PaySystem\BarcodeGenerator())->generate($url);

		return $image ? base64_encode($image) : '';
	}

	private function getSumTemplateParams(Payment $payment): array
	{
		Main\Loader::includeModule('currency');

		return [
			'SBERB2B_SUM_FORMATTED' => \CCurrencyLang::CurrencyFormat($payment->getSum(), $payment->getCurrency()),
		];
	}
}
