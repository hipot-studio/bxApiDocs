<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Infrastructure\Controller;

use Bitrix\Intranet\ActionFilter\AdminUser;
use Bitrix\Intranet\CurrentUser;
use Bitrix\Intranet\Public\Command\Otp\StartSetupConfirmationCallCommand;
use Bitrix\Intranet\Public\Command\Otp\StartLoginConfirmationCallCommand;
use Bitrix\Intranet\Public\Command\Otp\CompleteSetupConfirmationCallCommand;
use Bitrix\Intranet\Public\Command\Otp\CompleteLoginConfirmationCallCommand;
use Bitrix\Intranet\Public\Service\Otp\ConfirmationCallService;
use Bitrix\Intranet\Public\Provider\Otp\ConfirmationCallProvider;
use Bitrix\Intranet\Public\Dto\Otp\ConfirmationCall\Attempt;
use Bitrix\Intranet\Public\Dto\Otp\ConfirmationCall\ResponseResult;
use Bitrix\Intranet\Public\Dto\Otp\ConfirmationCall\Status;
use Bitrix\Intranet\Internal\Enum\Otp\PhoneConfirmationTerminalStatus;
use Bitrix\Intranet\Entity\Type\Email;
use Bitrix\Intranet\Entity\Type\Phone;
use Bitrix\Intranet\Exception\UpdateFailedException;
use Bitrix\Intranet\Internal\Access\Otp\UserPermission;
use Bitrix\Intranet\Internal\Entity\Otp\SmsSendResult;
use Bitrix\Intranet\Internal\Exception\SendException;
use Bitrix\Intranet\Internal\Integration\Main\LogoutService;
use Bitrix\Intranet\Internal\Integration\Main\Context\DomainProvider;
use Bitrix\Intranet\Internal\Integration\Bitrix24\NetworkLogoutUrlProvider;
use Bitrix\Intranet\Internal\Integration\Main\OtpSigner;
use Bitrix\Intranet\Internal\Integration\Main\VerifyEmailService;
use Bitrix\Intranet\Internal\Integration\Main\VerifyPhoneService;
use Bitrix\Intranet\Internal\Integration\Security\OtpSettings;
use Bitrix\Intranet\Internal\Integration\Security\DeferredSmsSendState;
use Bitrix\Intranet\Internal\Integration\Security\PersonalOtp;
use Bitrix\Intranet\Internal\Integration\Security\RecoveryCodes;
use Bitrix\Intranet\Internal\Service\Otp\ChannelRemovalService;
use Bitrix\Intranet\Internal\Service\Otp\DeferredSkipDeviceConnectAccess;
use Bitrix\Intranet\Internal\Service\Otp\MobilePush;
use Bitrix\Intranet\Internal\Service\Otp\PersonalMobilePush;
use Bitrix\Intranet\Internal\Service\Otp\RecoverAccessRequestService;
use Bitrix\Intranet\Internal\Service\Otp\SkipDeviceConnect;
use Bitrix\Intranet\Internal\Service\Otp\SkipDeviceConnectLockException;
use Bitrix\Intranet\Internal\Service\Otp\TrustedDeviceCheckService;
use Bitrix\Intranet\Public\Command\Otp\Notification\SendRequestRecoverAccessCommand;
use Bitrix\Intranet\Public\Command\Otp\SetLegacyOtpAllowedCommand;
use Bitrix\Intranet\Public\Enum\Otp\MessengerConfirmationTransport;
use Bitrix\Intranet\Public\Provider\Otp\DayListProvider;
use Bitrix\Intranet\Public\Service\Otp\PersonalOtpEnablementService;
use Bitrix\Intranet\Public\Provider\Otp\CurrentProvisioningProvider;
use Bitrix\Main\Engine\Action;
use Bitrix\Main\Engine\ActionFilter\Csrf;
use Bitrix\Main\Engine\ActionFilter\Scope;
use Bitrix\Intranet\Public\Service\Otp\MessengerConfirmationEndpoint;
use Bitrix\Intranet\Public\Type\Otp\OtpChannel;
use Bitrix\Intranet\Repository\UserRepository;
use Bitrix\Main\Application;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\ArgumentTypeException;
use Bitrix\Main\Analytics\AnalyticsEvent;
use Bitrix\Main\Command\Exception\CommandException;
use Bitrix\Main\Command\Exception\CommandValidationException;
use Bitrix\Main\Config\Option;
use Bitrix\Main\Data\Storage\Exception\StorageException;
use Bitrix\Main\Data\Storage\PersistentStorageInterface;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Engine\AutoWire\BinderArgumentException;
use Bitrix\Main\Engine\AutoWire\ExactParameter;
use Bitrix\Main\Engine\ActionFilter\Authentication;
use Bitrix\Main\Engine\ActionFilter\HttpMethod;
use Bitrix\Main\Engine\Controller;
use Bitrix\Main\Error;
use Bitrix\Main\HttpResponse;
use Bitrix\Main\Loader;
use Bitrix\Main\LoaderException;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Result;
use Bitrix\Main\SystemException;
use Bitrix\Main\Web\HttpHeaders;
use Bitrix\Security\Controller\PushOtp;
use Bitrix\Security\Mfa\Otp as SecurityOtp;
use Bitrix\Security\Mfa\OtpException;
use Bitrix\Intranet\Entity\User;

class Otp extends Controller
{
	private const ERROR_FORBIDDEN = 'forbidden';

	private const ERROR_CAPTCHA_REQUIRED = 'captcha_required';

	private const ERROR_SMS_UNAVAILABLE = 'sms_unavailable';
	private const CHANNEL_REMOVAL_ERROR_PHRASES = [
		ChannelRemovalService::ERROR_NO_RIGHTS => 'INTRANET_CONTROLLER_OTP_ERROR_CHANNEL_REMOVAL_NO_RIGHTS',
		ChannelRemovalService::ERROR_NO_TRUSTED_DEVICE => 'INTRANET_CONTROLLER_OTP_ERROR_CHANNEL_REMOVAL_NO_TRUSTED_DEVICE',
		ChannelRemovalService::ERROR_CHANNEL_EMPTY => 'INTRANET_CONTROLLER_OTP_ERROR_CHANNEL_REMOVAL_CHANNEL_EMPTY',
		ChannelRemovalService::ERROR_FAILED => 'INTRANET_CONTROLLER_OTP_ERROR_CHANNEL_REMOVAL_FAILED',
	];

	public function configureActions(): array
	{
		$messengerConfirmation = [
			'-prefilters' => [
				Authentication::class,
				HttpMethod::class,
			],
			'+prefilters' => [
				new HttpMethod([HttpMethod::METHOD_POST]),
			],
		];

		return [
			...parent::configureActions(),
			'getCurrentProvisioningUri' => [
				'prefilters' => [
					new Scope(Scope::AJAX),
					new Authentication(),
					new Csrf(),
					new HttpMethod([HttpMethod::METHOD_POST]),
				],
			],
			'activePushOtp' => [
				'+prefilters' => [
					new AdminUser(),
				],
			],
			'sendAuthSms' => [
				'-prefilters' => [
					'\Bitrix\Main\Engine\ActionFilter\Authentication',
				],
			],
			'sendAuthEmail' => [
				'-prefilters' => [
					'\Bitrix\Main\Engine\ActionFilter\Authentication',
				],
			],
			'sendMobilePush' => [
				'-prefilters' => [
					'\Bitrix\Main\Engine\ActionFilter\Authentication',
				],
			],
			'sendRequestRecoverAccess' => [
				'-prefilters' => [
					'\Bitrix\Main\Engine\ActionFilter\Authentication',
				],
			],
			'isRequestRecoverAccessSent' => [
				'-prefilters' => [
					'\Bitrix\Main\Engine\ActionFilter\Authentication',
				],
			],
			'canSendRequestRecoverAccess' => [
				'-prefilters' => [
					'\Bitrix\Main\Engine\ActionFilter\Authentication',
				],
			],
			'getRequestRecoverAccessStatus' => [
				'-prefilters' => [
					'\Bitrix\Main\Engine\ActionFilter\Authentication',
				],
			],
			'resetOtpSession' => [
				'-prefilters' => [
					'\Bitrix\Main\Engine\ActionFilter\Authentication',
				],
			],
			'generateRecoveryCodesFile' => [
				'-prefilters' => [
					'\Bitrix\Main\Engine\ActionFilter\Csrf',
				],
			],
			'logoutAll' => [
				'+prefilters' => [
					new HttpMethod([HttpMethod::METHOD_POST]),
				],
			],
			'startSetupConfirmationCall' => [
				'+prefilters' => [
					new HttpMethod([HttpMethod::METHOD_POST]),
				],
			],
			'getSetupConfirmationCallStatus' => [
				'+prefilters' => [
					new HttpMethod([HttpMethod::METHOD_POST]),
				],
			],
			'completeSetupConfirmationCall' => [
				'+prefilters' => [
					new HttpMethod([HttpMethod::METHOD_POST]),
				],
			],
			'startLoginConfirmationCall' => [
				'+prefilters' => [
					new HttpMethod([HttpMethod::METHOD_POST]),
				],
				'-prefilters' => [
					'\Bitrix\Main\Engine\ActionFilter\Authentication',
				],
			],
			'getLoginConfirmationCallStatus' => [
				'+prefilters' => [
					new HttpMethod([HttpMethod::METHOD_POST]),
				],
				'-prefilters' => [
					'\Bitrix\Main\Engine\ActionFilter\Authentication',
				],
			],
			'completeLoginConfirmationCall' => [
				'+prefilters' => [
					new HttpMethod([HttpMethod::METHOD_POST]),
				],
				'-prefilters' => [
					'\Bitrix\Main\Engine\ActionFilter\Authentication',
				],
			],
			'startSkipDeviceConnect' => [
				'-prefilters' => [
					'\\Bitrix\\Main\\Engine\\ActionFilter\\Authentication',
				],
				'+prefilters' => [
					new HttpMethod([HttpMethod::METHOD_POST]),
				],
			],
			'completeSkipDeviceConnect' => [
				'-prefilters' => [
					'\\Bitrix\\Main\\Engine\\ActionFilter\\Authentication',
				],
				'+prefilters' => [
					new HttpMethod([HttpMethod::METHOD_POST]),
				],
			],
			'cancelSkipDeviceConnect' => [
				'-prefilters' => [
					'\\Bitrix\\Main\\Engine\\ActionFilter\\Authentication',
				],
				'+prefilters' => [
					new HttpMethod([HttpMethod::METHOD_POST]),
				],
			],
			'changeAuthPhone' => $this->getDeferredContactActionConfig(),
			'sendConfirmationCode' => $this->getDeferredContactActionConfig(),
			'confirmationPhoneNumber' => $this->getDeferredContactActionConfig(),
			'changeAuthEmail' => $this->getDeferredContactActionConfig(),
			'sendEmailConfirmation' => $this->getDeferredContactActionConfig(),
			'confirmationEmail' => $this->getDeferredContactActionConfig(),
			'isTrusted' => [
				'+prefilters' => [
					new HttpMethod([HttpMethod::METHOD_POST]),
				],
			],
			'sendMessengerConfirmationRequest' => $messengerConfirmation,
			'getMessengerConfirmationRequestStatus' => $messengerConfirmation,
			'cancelMessengerConfirmationRequest' => $messengerConfirmation,
			'removeChannel' => [
				'+prefilters' => [
					new HttpMethod([HttpMethod::METHOD_POST]),
				],
			],
		];
	}

	protected function processBeforeAction(Action $action)
	{
		if (strtolower($action->getName()) === 'getcurrentprovisioninguri')
		{
			Application::getInstance()
				->getContext()
				->getResponse()
				->addHeader('Cache-Control', 'no-store, private, max-age=0')
				->addHeader('Pragma', 'no-cache')
			;
		}

		return parent::processBeforeAction($action);
	}

	public function getCurrentProvisioningUriAction(): ?array
	{
		try
		{
			$user = $this->getCurrentIntranetUser();
			if ($user === null || !$user->isCurrent() || !$this->canCurrentUserEditOtp($user))
			{
				$this->addError(new Error('Access denied.', 'OTP_EXPORT_ACCESS_DENIED'));

				return null;
			}

			$result = (new CurrentProvisioningProvider())->get($user);
			if (!$result->isSuccess())
			{
				$this->addError(new Error('Current OTP is unavailable.', 'OTP_EXPORT_UNAVAILABLE'));

				return null;
			}

			return ['provisioningUri' => $result->getData()['provisioningUri']];
		}
		catch (\Throwable)
		{
			$this->addError(new Error('Unable to export current OTP.', 'OTP_EXPORT_FAILED'));

			return null;
		}
	}

	private function getDeferredContactActionConfig(): array
	{
		return [
			'-prefilters' => ['\\Bitrix\\Main\\Engine\\ActionFilter\\Authentication'],
			'+prefilters' => [new HttpMethod([HttpMethod::METHOD_POST])],
		];
	}

	/**
	 * @throws BinderArgumentException
	 */
	public function getAutoWiredParameters()
	{
		return [
			new ExactParameter(
				User::class,
				'user',
				function ($className, $signedUserId) {
					$extractedUserId = (new OtpSigner())->extractUserId($signedUserId);

					if ($extractedUserId)
					{
						$user = (new UserRepository())->getUserById($extractedUserId);

						if ($user)
						{
							return $user;
						}
					}

					$this->addError(new Error('User not found'));

					return null;
				},
			),
			new ExactParameter(
				Phone::class,
				'phoneNumber',
				function ($className, $phoneNumber) {
					return new Phone($phoneNumber);
				},
			),
			new ExactParameter(
				Email::class,
				'email',
				function ($className, $email) {
					return new Email($email);
				},
			),
		];
	}

	public function activePushOtpAction(): Result
	{
		if (!Loader::includeModule('security'))
		{
			return (new Result())->addError(new Error('Module Security is not installed'));
		}

		MobilePush::createByDefault()->makeMandatory();

		return new Result();
	}

	public function startSkipDeviceConnectAction(?string $signedUserId = null): ?array
	{
		$skipDeviceConnect = $this->createSkipDeviceConnectService();

		if (!$this->isSkipDeviceConnectAllowed())
		{
			$this->addError(new Error('Skipping device connection is disabled', 'SKIP_DEVICE_CONNECT_DISABLED'));

			return null;
		}

		$user = $this->getSkipDeviceConnectUser($signedUserId);
		if (!$user)
		{
			$this->addError(new Error('No rights', 'SKIP_DEVICE_CONNECT_ACCESS_DENIED'));

			return null;
		}

		if (!$this->isSecurityModuleAvailable())
		{
			$this->addError(new Error('Module Security is not installed', 'SKIP_DEVICE_CONNECT_UNAVAILABLE'));

			return null;
		}

		$personalOtp = $this->createPersonalOtp($user);
		if (!$personalOtp->canSkipDeviceConnect())
		{
			$this->addError(new Error('OTP is already initialized', 'SKIP_DEVICE_CONNECT_OTP_INITIALIZED'));

			return null;
		}

		if (!$this->isPushOtpAvailable())
		{
			$this->addError(new Error('Push OTP is not available', 'SKIP_DEVICE_CONNECT_PUSH_UNAVAILABLE'));

			return null;
		}

		try
		{
			$flow = $skipDeviceConnect->start(
				$user,
				$this->isPhoneChannelAvailable($user),
				$this->isEmailChannelAvailable($user),
			);
		}
		catch (SkipDeviceConnectLockException)
		{
			$this->addError(new Error('Unable to start OTP setup', 'SKIP_DEVICE_CONNECT_LOCK_FAILED'));

			return null;
		}

		if ($flow === null)
		{
			$this->sendSkipDeviceConnectEvent('channel_unavailable');
			$this->addError(new Error('No confirmation channel is available', 'SKIP_DEVICE_CONNECT_NO_CHANNEL'));

			return null;
		}

		$this->sendSkipDeviceConnectEvent('started');

		return $flow;
	}

	public function completeSkipDeviceConnectAction(string $flowId, ?string $signedUserId = null): ?array
	{
		$skipDeviceConnect = $this->createSkipDeviceConnectService();
		$user = $this->getSkipDeviceConnectUser($signedUserId);

		if (!$user)
		{
			$this->addError(new Error('No rights', 'SKIP_DEVICE_CONNECT_ACCESS_DENIED'));

			return null;
		}

		try
		{
			return $skipDeviceConnect->runLocked(
				$user,
				function () use ($skipDeviceConnect, $user, $flowId): ?array {
					$availableChannels = $skipDeviceConnect->getAvailableChannels($user, $flowId);
					if ($availableChannels === [])
					{
						$this->sendSkipDeviceConnectEvent('callback_rejected');
						$this->addError(new Error('Skip device connection intent was not found', 'SKIP_DEVICE_CONNECT_NO_INTENT'));

						return null;
					}

					if ($skipDeviceConnect->isCompleted($user, $flowId))
					{
						return ['activated' => true];
					}

					$securityAvailable = $this->isSecurityModuleAvailable();
					if (
						$securityAvailable
						&& $this->wasSkipDeviceConnectCompletedByFlow($this->createPersonalOtp($user), $flowId)
					)
					{
						SecurityOtp::cleanCache($user->getId());
						$skipDeviceConnect->complete($user, $flowId);

						return ['activated' => true];
					}

					if (!$this->isSkipDeviceConnectAllowed())
					{
						$skipDeviceConnect->cancel($user, $flowId);
						$this->addError(new Error('Skipping device connection is disabled', 'SKIP_DEVICE_CONNECT_DISABLED'));

						return null;
					}

					if (!$securityAvailable || !$this->isPushOtpAvailable())
					{
						$this->addError(new Error('Push OTP is not available', 'SKIP_DEVICE_CONNECT_PUSH_UNAVAILABLE'));

						return null;
					}

					$confirmedChannel = $skipDeviceConnect->getConfirmedChannel($user, $flowId);
					if ($confirmedChannel === null)
					{
						$this->sendSkipDeviceConnectEvent('callback_rejected');
						$this->addError(new Error('The selected contact was not confirmed for this flow', 'SKIP_DEVICE_CONNECT_CHANNEL_NOT_CONFIRMED'));

						return null;
					}

					if (!$this->canLoginByChannel($user, $confirmedChannel))
					{
						$this->sendSkipDeviceConnectEvent('callback_rejected');
						$this->addError(new Error('The selected contact is not confirmed', 'SKIP_DEVICE_CONNECT_CHANNEL_UNCONFIRMED'));

						return null;
					}

					if (!$this->createPersonalOtp($user)->canSkipDeviceConnect())
					{
						$skipDeviceConnect->cancel($user, $flowId);
						$this->addError(new Error('OTP was initialized in another mode', 'SKIP_DEVICE_CONNECT_OTP_CONFLICT'));

						return null;
					}

					$currentUser = $this->getCurrentIntranetUser();
					if (
						$currentUser !== null
						&& !$this->checkPersonalOtpEnablement($currentUser->getId() ?? 0, $user->getId() ?? 0)
					)
					{
						return null;
					}

					$connection = Application::getConnection();
					$connection->startTransaction();
					try
					{
						$personalOtp = $this->createPersonalOtp($user);
						if (!$personalOtp->canSkipDeviceConnect())
						{
							$connection->commitTransaction();
							$skipDeviceConnect->cancel($user, $flowId);
							$this->addError(new Error('OTP was initialized in another mode', 'SKIP_DEVICE_CONNECT_OTP_CONFLICT'));

							return null;
						}

						$personalOtp->setupSkipDeviceConnect($flowId);
						if (!$this->canLoginByChannel($user, $confirmedChannel))
						{
							$connection->rollbackTransaction();
							SecurityOtp::cleanCache($user->getId());
							$this->sendSkipDeviceConnectEvent('callback_rejected');
							$this->addError(new Error('The selected contact is not confirmed', 'SKIP_DEVICE_CONNECT_CHANNEL_UNCONFIRMED'));

							return null;
						}

						$personalOtp->activate();
						if (!$personalOtp->isActivated())
						{
							throw new OtpException('Unable to activate Push OTP');
						}

						$connection->commitTransaction();
					}
					catch (OtpException $exception)
					{
						$connection->rollbackTransaction();
						SecurityOtp::cleanCache($user->getId());
						$this->addError(new Error($exception->getMessage(), 'SKIP_DEVICE_CONNECT_ACTIVATION_FAILED'));

						return null;
					}
					catch (\Throwable $exception)
					{
						$connection->rollbackTransaction();
						SecurityOtp::cleanCache($user->getId());

						throw $exception;
					}

					SecurityOtp::cleanCache($user->getId());
					$skipDeviceConnect->complete($user, $flowId);
					$this->sendSkipDeviceConnectEvent('activated');

					return ['activated' => true];
				},
			);
		}
		catch (SkipDeviceConnectLockException)
		{
			$this->addError(new Error('Unable to complete OTP setup', 'SKIP_DEVICE_CONNECT_LOCK_FAILED'));

			return null;
		}
	}

	private function wasSkipDeviceConnectCompletedByFlow(PersonalOtp $personalOtp, string $flowId): bool
	{
		$initParams = $personalOtp->getInitParams();

		return $personalOtp->isActivated()
			&& $personalOtp->isPushType()
			&& $personalOtp->isDeviceConnectSkipped()
			&& is_string($initParams['skipDeviceConnectFlowHash'] ?? null)
			&& hash_equals($initParams['skipDeviceConnectFlowHash'], hash('sha256', $flowId))
		;
	}

	public function cancelSkipDeviceConnectAction(string $flowId, ?string $signedUserId = null): void
	{
		$user = $this->getSkipDeviceConnectUser($signedUserId);
		if ($user !== null)
		{
			try
			{
				$this->createSkipDeviceConnectService()->cancel($user, $flowId);
			}
			catch (SkipDeviceConnectLockException)
			{
				$this->addError(new Error('Unable to cancel OTP setup', 'SKIP_DEVICE_CONNECT_LOCK_FAILED'));
			}
		}
	}

	protected function createSkipDeviceConnectService(): SkipDeviceConnect
	{
		return new SkipDeviceConnect(
			ServiceLocator::getInstance()->get(PersistentStorageInterface::class),
			(new DomainProvider())->getDomain(),
		);
	}

	protected function getCurrentIntranetUser(): ?User
	{
		$currentUserId = (int)CurrentUser::get()->getId();

		return $currentUserId > 0 ? (new UserRepository())->getUserById($currentUserId) : null;
	}

	protected function getSkipDeviceConnectUser(?string $signedUserId): ?User
	{
		$currentUser = $this->getCurrentIntranetUser();
		if ($currentUser !== null)
		{
			return $this->canCurrentUserEditOtp($currentUser) ? $currentUser : null;
		}

		if (!Loader::includeModule('security'))
		{
			return null;
		}

		$userId = (new DeferredSkipDeviceConnectAccess())->getDeferredUserId($signedUserId);

		return $userId === null ? null : $this->getIntranetUserById($userId);
	}

	protected function getIntranetUserById(int $userId): ?User
	{
		return (new UserRepository())->getUserById($userId);
	}

	private function canAccessContactConfirmation(
		User $user,
		?string $flowId,
		?string $signedUserId,
		string $channel,
	): bool
	{
		if ($this->getCurrentIntranetUser() !== null)
		{
			return $this->canCurrentUserEditOtp($user);
		}

		$deferredUser = $this->getSkipDeviceConnectUser($signedUserId);
		if ($deferredUser === null || $deferredUser->getId() !== $user->getId() || $flowId === null)
		{
			return false;
		}

		if (
			!$this->isSkipDeviceConnectAllowed()
			|| !$this->isSecurityModuleAvailable()
			|| !$this->isPushOtpAvailable()
			|| !$this->createPersonalOtp($user)->canSkipDeviceConnect()
		)
		{
			return false;
		}

		$skipDeviceConnect = $this->createSkipDeviceConnectService();
		if ($skipDeviceConnect->isCompleted($user, $flowId))
		{
			return false;
		}

		return in_array(
			$channel,
			$skipDeviceConnect->getAvailableChannels($user, $flowId),
			true,
		);
	}

	protected function createVerifyPhoneService(User $user): VerifyPhoneService
	{
		return VerifyPhoneService::createFor2Fa($user);
	}

	protected function requirePhoneConfirmation(User $user): void
	{
		PersonalMobilePush::createByUser($user)->requirePhoneConfirmation();
	}

	protected function clearPhoneConfirmationRequirement(User $user): void
	{
		PersonalMobilePush::createByUser($user)->clearPhoneConfirmationRequirement();
	}

	protected function canCurrentUserEditOtp(User $user): bool
	{
		return (new UserPermission($user))->canEdit();
	}

	protected function isSkipDeviceConnectAllowed(): bool
	{
		return Option::get('intranet', 'allow_skip_device_connect', 'Y') === 'Y';
	}

	protected function isPushOtpAvailable(): bool
	{
		return \Bitrix\Security\Mfa\Otp::isPushPossible();
	}

	protected function isSecurityModuleAvailable(): bool
	{
		return Loader::includeModule('security');
	}

	protected function isOtpEnabled(): bool
	{
		return (new OtpSettings())->isEnabled();
	}

	protected function createPersonalOtp(User $user): PersonalOtp
	{
		return new PersonalOtp($user);
	}

	private function checkPersonalOtpEnablement(int $actorUserId, int $targetUserId): bool
	{
		$result = (new PersonalOtpEnablementService())->check($actorUserId, $targetUserId);
		if ($result->isSuccess())
		{
			return true;
		}

		$this->addErrors($result->getErrors());

		return false;
	}

	protected function sendSkipDeviceConnectEvent(string $event): void
	{
		(new AnalyticsEvent($event, 'skip_device_connect', 'security'))->send();
	}

	protected function isSmsChannelAvailable(User $user): bool
	{
		return (new VerifyPhoneService($user))->canSendSms();
	}

	protected function isPhoneChannelAvailable(User $user): bool
	{
		return $this->isSmsChannelAvailable($user)
			|| $this->createConfirmationCallProvider()->isSetupAvailable((int)$user->getId())
		;
	}

	protected function isEmailChannelAvailable(User $user): bool
	{
		return (new VerifyEmailService($user))->canSendEmail();
	}

	protected function canLoginByChannel(User $user, string $channel): bool
	{
		return match ($channel)
		{
			SkipDeviceConnect::CHANNEL_PHONE => $this->hasConfirmedAuthPhone($user)
				&& $this->isPhoneChannelAvailable($user),
			SkipDeviceConnect::CHANNEL_EMAIL => (new VerifyEmailService($user))->canLoginByEmail(),
			default => false,
		};
	}

	private function hasConfirmedAuthPhone(User $user): bool
	{
		$phoneNumber = (string)$user->getAuthPhoneNumber();

		return $phoneNumber !== ''
			&& (new VerifyPhoneService($user))->isConfirmed(new Phone($phoneNumber))
		;
	}

	public function setupPushOtpAction(User $user, string $secret, string $sync1, array $initParams = []): bool
	{
		if (!Loader::includeModule('security'))
		{
			$this->addError(new Error('Module Security is not installed'));

			return false;
		}

		try
		{
			$permission = new UserPermission($user);

			if (!$permission->canEdit())
			{
				$this->addError(new Error("No rights"));

				return false;
			}

			if (!$this->checkPersonalOtpEnablement(
				$this->getCurrentIntranetUser()?->getId() ?? 0,
				$user->getId() ?? 0,
			))
			{
				return false;
			}

			$otp = PersonalMobilePush::createByUser($user);
			$otp->setup($secret, $sync1, $initParams);

			return true;
		}
		catch (OtpException $e)
		{
			$this->addError(new Error($e->getMessage()));

			return false;
		}
	}

	public function resumeOtpAction(User $user): bool
	{
		if (!Loader::includeModule('security'))
		{
			$this->addError(new Error('Module Security is not installed'));

			return false;
		}

		try
		{
			$permission = new UserPermission($user);

			if (!$permission->canActivate())
			{
				$this->addError(new Error("No rights"));

				return false;
			}

			if (!$this->checkPersonalOtpEnablement(
				$this->getCurrentIntranetUser()?->getId() ?? 0,
				$user->getId() ?? 0,
			))
			{
				return false;
			}

			(new PersonalOtp($user))->activate();

			return true;
		}
		catch (OtpException $e)
		{
			$this->addError(new Error($e->getMessage()));

			return false;
		}
	}

	public function pauseOtpAction(User $user, int $days): bool
	{
		if (!Loader::includeModule('security'))
		{
			$this->addError(new Error('Module Security is not installed'));

			return false;
		}

		try
		{
			$permission = new UserPermission($user);

			if (!$permission->canDeactivate())
			{
				$this->addError(new Error("No rights"));

				return false;
			}

			$dayListProvider = new DayListProvider();
			$rawDays = $this->getRequest()->get('days');

			if ($rawDays !== null && !$dayListProvider->isAllowedRawPeriod($user, $rawDays))
			{
				$this->addError(new Error("Invalid period"));

				return false;
			}

			if (!$dayListProvider->isAllowedPeriod($user, $days))
			{
				$this->addError(new Error("Invalid period"));

				return false;
			}

			(new PersonalOtp($user))->deactivate($days);

			return true;
		}
		catch (OtpException $e)
		{
			$this->addError(new Error($e->getMessage()));

			return false;
		}
	}

	/**
	 * @throws CommandValidationException
	 * @throws CommandException
	 */
	public function sendRequestRecoverAccessAction(): void
	{
		if (!Loader::includeModule('security'))
		{
			$this->addError(new Error('Module Security is not installed'));

			return;
		}

		$user = $this->getOtpSessionUser();
		if (!$user)
		{
			return;
		}

		if (!$this->canUseRecoverAccessRequest($user))
		{
			return;
		}

		(new SendRequestRecoverAccessCommand($user))->run();
	}

	public function isRequestRecoverAccessSentAction(): ?bool
	{
		if (!Loader::includeModule('security'))
		{
			$this->addError(new Error('Module Security is not installed'));

			return null;
		}

		$user = $this->getOtpSessionUser();
		if (!$user || !$this->canUseRecoverAccessRequest($user))
		{
			return null;
		}

		return (new RecoverAccessRequestService())->isSent($user);
	}

	public function canSendRequestRecoverAccessAction(): ?bool
	{
		if (!Loader::includeModule('security'))
		{
			$this->addError(new Error('Module Security is not installed'));

			return null;
		}

		$user = $this->getOtpSessionUser();
		if (!$user || !$this->canUseRecoverAccessRequest($user))
		{
			return null;
		}

		return (new RecoverAccessRequestService())->canSend($user);
	}

	public function getRequestRecoverAccessStatusAction(): array
	{
		if (!Loader::includeModule('security'))
		{
			$this->addError(new Error('Module Security is not installed'));

			return [];
		}

		$user = $this->getOtpSessionUser();
		if (!$user || !$this->canUseRecoverAccessRequest($user))
		{
			return [];
		}

		$recoverAccessRequestService = new RecoverAccessRequestService();

		return $recoverAccessRequestService->getStatus($user);
	}

	protected function getOtpSessionUser(): ?User
	{
		if (!Loader::includeModule('security'))
		{
			return null;
		}

		$otpParams = \Bitrix\Security\Mfa\Otp::getDeferredParams();
		$userId = (int)($otpParams['USER_ID'] ?? 0);

		if ($userId <= 0)
		{
			$this->addError(new Error('User not found'));

			return null;
		}

		$user = (new UserRepository())->getUserById($userId);
		if (!$user)
		{
			$this->addError(new Error('User not found'));

			return null;
		}

		return $user;
	}

	private function canUseRecoverAccessRequest(User $user): bool
	{
		$currentUserId = (int)CurrentUser::get()->getId();
		if ($currentUserId > 0 && !(new UserPermission($user))->canEdit())
		{
			$this->addError(new Error('No rights'));

			return false;
		}

		return true;
	}

	/**
	 * @throws ArgumentException
	 */
	public function changeAuthPhoneAction(
		User $user,
		Phone $phoneNumber,
		?string $flowId = null,
		?string $signedUserId = null,
	): bool
	{
		if (!Loader::includeModule('security'))
		{
			$this->addError(new Error('Module Security is not installed'));

			return false;
		}

		try
		{
			if (!$this->canAccessContactConfirmation($user, $flowId, $signedUserId, SkipDeviceConnect::CHANNEL_PHONE))
			{
				$this->addError(new Error("No rights"));

				return false;
			}

			$verifyPhoneService = $this->createVerifyPhoneService($user);
			$verifyPhoneService->changeAuthPhone($phoneNumber);

			if (!$verifyPhoneService->isConfirmed($phoneNumber))
			{
				$this->requirePhoneConfirmation($user);
			}

			return true;
		}
		catch (UpdateFailedException $exception)
		{
			$this->addErrors($exception->getErrors()->getValues());

			return false;
		}
		catch (ArgumentException $exception)
		{
			$this->addError(new Error(Loc::getMessage('INTRANET_CONTROLLER_OTP_ERROR_PHONE_NUMBER')));

			return false;
		}
	}

	public function sendConfirmationCodeAction(
		User $user,
		string $smsTemplate = 'SMS_USER_CONFIRM_NUMBER',
		?string $flowId = null,
		?string $signedUserId = null,
	): ?array
	{
		if (!$this->canAccessContactConfirmation($user, $flowId, $signedUserId, SkipDeviceConnect::CHANNEL_PHONE))
		{
			$this->addError(new Error("No rights"));

			return [];
		}

		if (!$this->isSmsChannelAvailable($user))
		{
			$this->addError(new Error('Sms confirmation is unavailable.', self::ERROR_SMS_UNAVAILABLE));

			return null;
		}

		$this->createConfirmationCallService()->noticeSmsUse();

		try
		{
			$sent = $this->createVerifyPhoneService($user)->sendCodeByTemplate($smsTemplate);

			return $this->withSmsResendAt($sent, 'DATE_SEND');
		}
		catch (SendException $exception)
		{
			$this->addErrors($exception->getErrors()->getValues());
			$ts = (new UserRepository())->getTsSentConfirmationCode($user->getId()) ?? 0;
			$passed = time() - $ts;

			return $this->withSmsResendAt(
				['DATE_SEND' => max(0, \CUser::PHONE_CODE_RESEND_INTERVAL - $passed)],
				'DATE_SEND',
			);
		}
	}

	/**
	 * @throws SystemException|LoaderException
	 */
	public function confirmationPhoneNumberAction(
		User $user,
		string $code,
		?string $flowId = null,
		?string $signedUserId = null,
	): ?bool
	{
		if (!Loader::includeModule('security'))
		{
			$this->addError(new Error('Module Security is not installed'));

			return false;
		}

		try
		{
			if (!$this->canAccessContactConfirmation($user, $flowId, $signedUserId, SkipDeviceConnect::CHANNEL_PHONE))
			{
				$this->addError(new Error("No rights"));

				return false;
			}

			$confirmation = function () use ($user, $code): bool
			{
				$confirmed = $this->createVerifyPhoneService($user)->confirmPhoneNumber($code);
				if ($confirmed)
				{
					$this->clearPhoneConfirmationRequirement($user);
					$this->createConfirmationCallService()->closeAfterSmsConfirmation($user);
				}

				return $confirmed;
			};

			return $flowId === null
				? $confirmation()
				: $this->runSkipDeviceConnectConfirmation(
					$user,
					$flowId,
					SkipDeviceConnect::CHANNEL_PHONE,
					$confirmation,
				)
			;
		}
		catch (SendException $exception)
		{
			$this->addErrors($exception->getErrors()->getValues());

			return false;
		}
	}

	public function startSetupConfirmationCallAction(User $user, Phone $phoneNumber, int $phoneRevision): ?array
	{
		if (!$this->canSetupConfirmationCall($user))
		{
			return null;
		}

		return $this->respondWithConfirmationCall(
			(new StartSetupConfirmationCallCommand($user, $phoneNumber, $this->createConfirmationCallService()))->run(),
		);
	}

	public function getSetupConfirmationCallStatusAction(
		User $user,
		string $confirmationCallId,
		int $phoneRevision,
	): ?array
	{
		if (!$this->canSetupConfirmationCall($user))
		{
			return null;
		}

		return $this->respondWithConfirmationCall(
			$this->createConfirmationCallProvider()->getSetupStatus($user, $confirmationCallId),
		);
	}

	public function completeSetupConfirmationCallAction(
		User $user,
		string $confirmationCallId,
		int $phoneRevision,
		?string $flowId = null,
	): ?array
	{
		if (!$this->canSetupConfirmationCall($user))
		{
			return null;
		}

		$response = null;
		$confirmation = function () use ($user, $confirmationCallId, &$response): bool
		{
			$response = $this->respondWithConfirmationCall(
				(new CompleteSetupConfirmationCallCommand(
					$user,
					$confirmationCallId,
					$this->createConfirmationCallService(),
				))->run(),
			);

			return ($response['terminalStatus'] ?? null) === ConfirmationCallService::TERMINAL_STATUS_CONFIRMED_BY_CALL;
		};

		if ($flowId === null)
		{
			$confirmation();
		}
		else
		{
			$this->runSkipDeviceConnectConfirmation(
				$user,
				$flowId,
				SkipDeviceConnect::CHANNEL_PHONE,
				$confirmation,
			);
		}

		return $response;
	}

	private function canSetupConfirmationCall(User $user): bool
	{
		if ((new UserPermission($user))->canEdit())
		{
			return true;
		}

		$this->addError(new Error('No rights', self::ERROR_FORBIDDEN));
		$this->createConfirmationCallService()->noticeForbiddenSetup();

		return false;
	}

	public function startLoginConfirmationCallAction(): ?array
	{
		return $this->respondWithConfirmationCall(
			(new StartLoginConfirmationCallCommand($this->createConfirmationCallService()))->run(),
		);
	}

	public function getLoginConfirmationCallStatusAction(string $confirmationCallId): ?array
	{
		return $this->respondWithConfirmationCall(
			$this->createConfirmationCallProvider()->getLoginStatus($confirmationCallId),
		);
	}

	public function completeLoginConfirmationCallAction(
		string $confirmationCallId,
		string $rememberDevice = 'N',
		string $captchaWord = '',
		string $captchaSid = '',
	): ?array
	{
		$response = $this->respondWithConfirmationCall(
			(new CompleteLoginConfirmationCallCommand(
				$confirmationCallId,
				$rememberDevice,
				$captchaWord,
				$captchaSid,
				$this->createConfirmationCallService(),
			))->run(),
		);
		if ($response === null)
		{
			$this->demandCaptchaOfRejectedCompletion();
		}

		return $response;
	}

	private function demandCaptchaOfRejectedCompletion(): void
	{
		if ($this->getErrorByCode(ConfirmationCallService::ERROR_COMPLETION_FAILED) === null)
		{
			return;
		}

		if (!Loader::includeModule('security') || !\Bitrix\Security\Mfa\Otp::isCaptchaRequired())
		{
			return;
		}

		global $APPLICATION;

		$this->addError(new Error(
			'Confirmation call completion requires a captcha.',
			self::ERROR_CAPTCHA_REQUIRED,
			['captchaSid' => (string)$APPLICATION->CaptchaGetCode()],
		));
	}

	private function withSmsResendAt(mixed $response, string $intervalKey): mixed
	{
		if (!is_array($response) || !isset($response[$intervalKey]) || !is_numeric($response[$intervalKey]))
		{
			return $response;
		}

		return $response + ['smsResendAt' => time() + (int)$response[$intervalKey]];
	}

	protected function createConfirmationCallService(): ConfirmationCallService
	{
		return new ConfirmationCallService();
	}

	protected function createConfirmationCallProvider(): ConfirmationCallProvider
	{
		return new ConfirmationCallProvider($this->createConfirmationCallService());
	}

	private function respondWithConfirmationCall(Result $result): ?array
	{
		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		$data = $result instanceof ResponseResult ? $result->getPayload() : null;
		if ($data instanceof Attempt)
		{
			return [
				'confirmationCallId' => $data->confirmationCallId,
				'providerPhoneNumber' => $data->providerPhoneNumber,
				'expiresAt' => $data->expiresAt,
				'pullConfig' => $data->pullConfig,
			];
		}

		if ($data instanceof Status)
		{
			return [
				'status' => $data->status->value,
				'reason' => $data->reason,
			];
		}

		if ($data instanceof PhoneConfirmationTerminalStatus)
		{
			return ['terminalStatus' => $data->value];
		}

		$this->addError(new Error(
			'Confirmation call is unavailable.',
			ConfirmationCallService::ERROR_UNAVAILABLE,
		));

		return null;
	}

	public function changeAuthEmailAction(Email $email, ?string $flowId = null, ?string $signedUserId = null)
	{
		if (!Loader::includeModule('security'))
		{
			$this->addError(new Error('Module Security is not installed'));

			return false;
		}

		if ($this->getCurrentIntranetUser() !== null)
		{
			return $this->forward(PushOtp::class, 'sendConfirmationEmail', ['email' => $email->getValue()]);
		}

		return $this->sendDeferredEmailConfirmation($email, $flowId, $signedUserId);
	}

	public function sendEmailConfirmationAction(Email $email, ?string $flowId = null, ?string $signedUserId = null)
	{
		if (!Loader::includeModule('security'))
		{
			$this->addError(new Error('Module Security is not installed'));

			return [];
		}

		if ($this->getCurrentIntranetUser() !== null)
		{
			return $this->forward(PushOtp::class, 'sendConfirmationEmail', ['email' => $email->getValue()]);
		}

		return $this->sendDeferredEmailConfirmation($email, $flowId, $signedUserId);
	}

	private function sendDeferredEmailConfirmation(Email $email, ?string $flowId, ?string $signedUserId): ?array
	{
		$user = $this->getSkipDeviceConnectUser($signedUserId);
		if (
			$user === null
			|| $flowId === null
			|| !$this->canAccessContactConfirmation($user, $flowId, $signedUserId, SkipDeviceConnect::CHANNEL_EMAIL)
			|| !$this->isEmailChannelAvailable($user)
		)
		{
			$this->addError(new Error('No rights', 'SKIP_DEVICE_CONNECT_ACCESS_DENIED'));

			return null;
		}

		return $this->forward(PushOtp::class, 'sendConfirmationEmail', ['email' => $email->getValue()]);
	}

	/**
	 * @throws SystemException|LoaderException
	 */
	public function confirmationEmailAction(
		string $code,
		string $signedData,
		?string $flowId = null,
		?string $signedUserId = null,
	)
	{
		if (!Loader::includeModule('security'))
		{
			$this->addError(new Error('Module Security is not installed'));

			return false;
		}

		$user = $this->getCurrentIntranetUser();
		if ($user === null)
		{
			$user = $this->getSkipDeviceConnectUser($signedUserId);
			if (
				$user === null
				|| $flowId === null
				|| !$this->canAccessContactConfirmation($user, $flowId, $signedUserId, SkipDeviceConnect::CHANNEL_EMAIL)
				|| !$this->isEmailChannelAvailable($user)
			)
			{
				$this->addError(new Error('No rights', 'SKIP_DEVICE_CONNECT_ACCESS_DENIED'));

				return false;
			}

			$confirmation = function () use ($user, $code, $signedData, $flowId, $signedUserId): bool {
				if (
					!$this->canAccessContactConfirmation($user, $flowId, $signedUserId, SkipDeviceConnect::CHANNEL_EMAIL)
					|| !$this->isEmailChannelAvailable($user)
				)
				{
					$this->addError(new Error('No rights', 'SKIP_DEVICE_CONNECT_ACCESS_DENIED'));

					return false;
				}
				$this->forward(PushOtp::class, 'confirmEmail', [
					'code' => $code,
					'signedData' => $signedData,
				]);
				if ($this->hasErrors())
				{
					return false;
				}

				return $this->canLoginByChannel($user, SkipDeviceConnect::CHANNEL_EMAIL);
			};

			return $this->runSkipDeviceConnectConfirmation(
				$user,
				$flowId,
				SkipDeviceConnect::CHANNEL_EMAIL,
				$confirmation,
			);
		}

		$confirmation = function () use ($code, $signedData): bool
		{
			$this->forward(PushOtp::class, 'confirmEmail', [
				'code' => $code,
				'signedData' => $signedData,
			]);

			return !$this->hasErrors();
		};

		return $user !== null && $flowId !== null
			? $this->runSkipDeviceConnectConfirmation(
				$user,
				$flowId,
				SkipDeviceConnect::CHANNEL_EMAIL,
				$confirmation,
			)
			: $confirmation()
		;
	}

	private function runSkipDeviceConnectConfirmation(
		User $user,
		string $flowId,
		string $channel,
		callable $confirmation,
	): bool
	{
		$skipDeviceConnect = $this->createSkipDeviceConnectService();
		try
		{
			return $skipDeviceConnect->runLocked(
				$user,
				function () use ($skipDeviceConnect, $user, $flowId, $channel, $confirmation): bool {
					if (
						$skipDeviceConnect->isCompleted($user, $flowId)
						|| !in_array($channel, $skipDeviceConnect->getAvailableChannels($user, $flowId), true)
					)
					{
						$this->addError(new Error('Skip device connection intent was not found', 'SKIP_DEVICE_CONNECT_NO_INTENT'));

						return false;
					}

					if (!$confirmation())
					{
						return false;
					}

					$skipDeviceConnect->confirmChannel($user, $flowId, $channel);

					return true;
				},
			);
		}
		catch (SkipDeviceConnectLockException)
		{
			$this->addError(new Error('Unable to confirm OTP setup channel', 'SKIP_DEVICE_CONNECT_LOCK_FAILED'));

			return false;
		}
		catch (StorageException)
		{
			$this->addError(new Error('Unable to save OTP setup channel', 'SKIP_DEVICE_CONNECT_STORAGE_FAILED'));

			return false;
		}
	}

	/**
	 * @throws SystemException|LoaderException
	 */
	public function sendAuthSmsAction(): ?array
	{
		if (!Loader::includeModule('security'))
		{
			$this->addError(new Error('Module Security is not installed'));

			return [];
		}

		$smsSendState = new DeferredSmsSendState();
		$binding = $smsSendState->capture();
		$response = $this->withSmsResendAt($this->forward(PushOtp::class, 'sendSms'), 'timeLeft');
		if ($binding !== null)
		{
			$smsSendState->record($binding, SmsSendResult::fromResponse($response, $this->getErrors()));
		}

		if ($this->getErrors() === [])
		{
			$this->createConfirmationCallService()->noticeSmsUse(true);
		}

		return $response;
	}

	/**
	 * @throws SystemException|LoaderException
	 */
	public function sendAuthEmailAction(): ?array
	{
		if (!Loader::includeModule('security'))
		{
			$this->addError(new Error('Module Security is not installed'));

			return [];
		}

		return $this->forward(PushOtp::class, 'sendEmail');
	}

	/**
	 * @throws SystemException|LoaderException
	 */
	public function sendMobilePushAction(string $channelTag): mixed
	{
		if (!Loader::includeModule('security'))
		{
			$this->addError(new Error('Module Security is not installed'));

			return [];
		}

		return $this->forward(PushOtp::class, 'sendMobilePush', [
			'channelTag' => $channelTag,
		]);
	}

	public function setLegacyOtpAllowedAction(int $userId, string $allowed): bool
	{
		$user = (new UserRepository())->getUserById($userId);

		if (!$user)
		{
			$this->addError(new Error('User not found'));

			return false;
		}

		$permission = new UserPermission($user);

		if (!$permission->canCurrentUserEdit())
		{
			$this->addError(new Error('No rights'));

			return false;
		}

		$result = (new SetLegacyOtpAllowedCommand($user, $allowed === 'Y'))->run();

		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return false;
		}

		return true;
	}

	/**
	 * @throws ArgumentTypeException
	 * @throws LoaderException
	 */
	public function getConfigAction(User $user): array
	{
		if (!Loader::includeModule('security'))
		{
			$this->addError(new Error('Module Security is not installed'));

			return [];
		}

		$permission = new UserPermission($user);

		if (!$permission->canEdit())
		{
			$this->addError(new Error("No rights"));

			return [];
		}

		return (new PersonalOtp($user))->getOtpConfig();
	}

	public function removeChannelAction(User $user, string $channel): ?array
	{
		$otpChannel = $this->prepareChannelRemoval($channel);
		if ($otpChannel === null)
		{
			return null;
		}

		$result = $this->createChannelRemovalService()->removeChannel($user, $otpChannel);

		if (!$result->isSuccess())
		{
			$this->addChannelRemovalErrors($result);

			return null;
		}

		return [
			'removed' => true,
			'phoneNumber' => null,
			'email' => null,
			'hasTrustedDeviceBinding' => $result->getData()['hasTrustedDeviceBinding'],
		];
	}

	protected function createChannelRemovalService(): ChannelRemovalService
	{
		return new ChannelRemovalService();
	}

	private function prepareChannelRemoval(string $channel): ?OtpChannel
	{
		if (!$this->isSecurityModuleAvailable())
		{
			$this->addError(new Error('Module Security is not installed'));

			return null;
		}

		if (!$this->isOtpEnabled())
		{
			$this->addError(new Error('Two-factor authentication is disabled', 'CHANNEL_REMOVAL_OTP_DISABLED'));

			return null;
		}

		$otpChannel = OtpChannel::tryFrom($channel);
		if ($otpChannel === null)
		{
			$this->addError(new Error('Unsupported channel', 'CHANNEL_REMOVAL_INVALID_CHANNEL'));
		}

		return $otpChannel;
	}

	private function addChannelRemovalErrors(Result $result): void
	{
		foreach ($result->getErrors() as $error)
		{
			$phraseCode = self::CHANNEL_REMOVAL_ERROR_PHRASES[$error->getCode()] ?? null;

			$this->addError(
				$phraseCode === null
					? $error
					: new Error((string)Loc::getMessage($phraseCode), $error->getCode()),
			);
		}
	}

	public function logoutAllAction(
		User $user,
		string $keepTrustedDevice = 'N',
		?string $backurl = null,
	): ?array
	{
		if (!$user->isCurrent())
		{
			$this->addError(new Error("No rights"));

			return null;
		}

		$logoutService = $this->createLogoutService($user);

		if ($keepTrustedDevice === 'Y')
		{
			$logoutResult = $logoutService->logoutAllExceptTrustedDeviceWithResult();
		}
		else
		{
			$logoutResult = $logoutService->logoutAllWithResult();
		}

		if (!$logoutResult->isSuccess())
		{
			$this->addErrors($logoutResult->getErrors());

			return null;
		}

		return [
			'networkLogoutUrl' => $this->createNetworkLogoutUrlProvider()->getUrl(
				(int)$user->getId(),
				$backurl,
			),
		];
	}

	public function isTrustedAction(string $secretFingerprint): ?array
	{
		if ($this->getScope() !== Controller::SCOPE_REST)
		{
			$this->addError(new Error('The method is available over REST only', 'REST_ONLY'));

			return null;
		}

		if (preg_match('/^[0-9a-fA-F]{64}$/D', $secretFingerprint) !== 1)
		{
			$this->addError(new Error('Malformed secret fingerprint', 'INVALID_FINGERPRINT'));

			return null;
		}

		$user = $this->getCurrentIntranetUser();
		if ($user === null)
		{
			$this->addError(new Error('Authentication is required', 'NOT_AUTHENTICATED'));

			return null;
		}

		$result = $this->createTrustedDeviceCheckService()
			->check($user, $secretFingerprint)
		;

		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		return [
			'isTrusted' => $result->getData()['isTrusted'],
		];
	}

	protected function createTrustedDeviceCheckService(): TrustedDeviceCheckService
	{
		return new TrustedDeviceCheckService();
	}

	protected function createLogoutService(User $user): LogoutService
	{
		return new LogoutService($user);
	}

	protected function createNetworkLogoutUrlProvider(): NetworkLogoutUrlProvider
	{
		return new NetworkLogoutUrlProvider();
	}

	public function resetOtpSessionAction(): void
	{
		if (!Loader::includeModule('security'))
		{
			$this->addError(new Error('Module Security is not installed'));

			return;
		}

		\Bitrix\Security\Mfa\Otp::setDeferredParams(null);
	}

	public function generateRecoveryCodesFileAction(): ?HttpResponse
	{
		if (!Loader::includeModule('security'))
		{
			$this->addError(new Error('Module Security is not installed'));

			return null;
		}

		$user = new User((int)CurrentUser::get()->getId());
		$recoveryCodes = new RecoveryCodes($user);
		$codes = $recoveryCodes->getList(true, true);

		if (empty($codes))
		{
			$this->addError(new Error('No recovery codes available'));

			return null;
		}

		$response = $recoveryCodes->prepareFileContent($codes);

		$httpResponse = new HttpResponse();
		$httpResponse->setContent($response);
		$headers = new HttpHeaders([
			'Content-Type' => 'text/plain',
			'Content-Disposition' => 'attachment; filename="recovery_codes.txt"',
			'Content-Transfer-Encoding' => 'binary',
			'Content-Length' => (string)strlen($response),
		]);
		$httpResponse->setHeaders($headers);

		return $httpResponse;
	}

	public function sendMessengerConfirmationRequestAction(): ?array
	{
		return $this->respondMessengerConfirmation(
			$this->getMessengerConfirmationEndpoint()->createRequest(withPullConfig: true),
		);
	}

	public function getMessengerConfirmationRequestStatusAction(string $requestId): ?array
	{
		return $this->respondMessengerConfirmation(
			$this->getMessengerConfirmationEndpoint()->readStatus($requestId),
		);
	}

	public function cancelMessengerConfirmationRequestAction(string $requestId): ?array
	{
		return $this->respondMessengerConfirmation(
			$this->getMessengerConfirmationEndpoint()->cancel($requestId),
		);
	}

	private function getMessengerConfirmationEndpoint(): MessengerConfirmationEndpoint
	{
		return new MessengerConfirmationEndpoint(MessengerConfirmationTransport::Web->getSessionKey());
	}

	private function respondMessengerConfirmation(Result $result): ?array
	{
		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		return $result->getData();
	}
}
