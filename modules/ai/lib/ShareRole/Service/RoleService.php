<?php declare(strict_types=1);

namespace Bitrix\AI\ShareRole\Service;

use Bitrix\AI\Container;
use Bitrix\AI\Controller\ShareRole;
use Bitrix\AI\Entity\AccessCodeTrait;
use Bitrix\AI\Enum\RoleAvatarSize;
use Bitrix\AI\Facade\User;
use Bitrix\AI\Helper;
use Bitrix\AI\Integration\Intranet\DepartmentService;
use Bitrix\AI\Integration\Socialnetwork\GroupService;
use Bitrix\AI\Role\RoleManager;
use Bitrix\AI\SharePrompt\Service\PromptService;
use Bitrix\AI\ShareRole\Dto\CreateDto;
use Bitrix\AI\ShareRole\Dto\RoleForUpdateDto;
use Bitrix\AI\ShareRole\Repository\RolePromptRepository;
use Bitrix\AI\ShareRole\Repository\RoleRepository;
use Bitrix\AI\ShareRole\Repository\TranslateDescriptionRepository;
use Bitrix\AI\ShareRole\Repository\TranslateNameRepository;
use Bitrix\AI\Synchronization\RoleSync;
use Bitrix\Main\Access\AccessCode;
use Bitrix\Main\Engine\Response\BFile;
use Bitrix\Main\Engine\UrlManager;
use Bitrix\Main\Entity\AddResult;
use Bitrix\Main\ORM\Data\UpdateResult;
use Bitrix\Main\Result;
use CFile;

class RoleService
{
	use AccessCodeTrait;

	private const INITIAL_CHAT_ACTIONS = [
		'universal_how_to_properly_write_a_business_letter',
		'universal_ideas_on_how_to_make_meetings_more_concise_and_substantive',
		'universal_ideas_for_short_breaks_for_physical_exercises',
	];
	private const IMAGE_SIZES = [
		'large' => 256,
		'medium' => 128,
		'small' => 64,
	];
	private const DEFAULT_AVATAR_PATH = '/bitrix/js/ai/role-master/images/role-master-default-avatar.png';

	public function __construct(
		protected RoleRepository $roleRepository,
		protected RolePromptRepository $rolePromptRepository,
		protected TranslateNameRepository $translateNameRepository,
		protected TranslateDescriptionRepository $translateDescriptionRepository,
		protected GroupService $groupService,
		protected DepartmentService $departmentService,
	)
	{
	}

	public function createRole(CreateDto $createDto): UpdateResult|AddResult
	{
		$createDto->roleCode = Helper::generateUUID();

		return $this->saveRole($createDto);
	}

	public function saveRole(CreateDto $createDto): AddResult|UpdateResult|Result
	{
		$roleData = [
			'code' => $createDto->roleCode,
			'hash' => $createDto->getHash(),
			'name_translates' => [User::getUserLanguage() => $createDto->roleTitle],
			'description_translates' => [User::getUserLanguage() => $createDto->roleDescription],
			'instruction' => $createDto->roleText,
			'industry_code' => $createDto->industryCode,
			'is_system' => 'N',
			'avatar' => [
				'fileIds' =>
					[
						'large' => null,
						'medium' => null,
						'small' => null,
					]
			],
		];

		$needToResetAvatarCache = false;
		if (!empty($createDto->roleAvatarFile) && is_null(CFile::CheckImageFile($createDto->roleAvatarFile)))
		{
			$fileIds = $this->resizeAndSaveAvatar($createDto->roleAvatarFile);
			$createDto->roleAvatar = ['fileIds' => $fileIds];
			$roleData['avatar'] = $createDto->roleAvatar;
			$needToResetAvatarCache = true;
		}

		$result = (new RoleSync())->updateRoleByFields($roleData, $createDto->userCreatorId);

		if ($needToResetAvatarCache && $result->isSuccess())
		{
			RoleManager::resetRolesWithAvatarsCache();
		}

		return $result;
	}

	public function addCreationActions(int $roleId): void
	{
		$promptIds = self::getPromptService()->getPromptIdsByCodes(self::INITIAL_CHAT_ACTIONS);

		$this->rolePromptRepository->addPromptsToRole($roleId, $promptIds);
	}

	public function getRoleByCode(array $data): ?array
	{
		if (empty($data))
		{
			return null;
		}

		$code = '';
		if (array_key_exists('CODE', $data))
		{
			$code = $data['CODE'];
		}

		if (empty($code))
		{
			return null;
		}

		$role = $this->roleRepository->getByCode($code);

		if (!$role)
		{
			return null;
		}

		return $role;
	}

	public function getMainRoleDataByCode(string $code): array
	{
		$roleData = $this->roleRepository->getByCode($code);
		if (empty($roleData['ID']))
		{
			return [null, null];
		}

		return [(int)$roleData['ID'], $roleData['IS_SYSTEM'] === 'Y'];
	}

	public function getRoleByIdForUpdate(int $roleId): ?RoleForUpdateDto
	{
		$roleData = $this->roleRepository->getByIdForUpdate($roleId);
		if (empty($roleData))
		{
			return null;
		}
		$roleData['ACCESS_CODES'] = $this->removeDeletedAccessCodes($roleData['ACCESS_CODES']);
		$roleData['AVATAR_URL'] = $this->getAvatarLink($roleId, RoleAvatarSize::Medium, $roleData['HASH']);

		return new RoleForUpdateDto($roleData);
	}

	protected function removeDeletedAccessCodes(string $accessCodes): string
	{
		$accessCodesArray = explode(',', $accessCodes);

		$ids = $this->collectEntityIdsByTypes(
			$accessCodesArray,
			[AccessCode::TYPE_SOCNETGROUP, AccessCode::TYPE_DEPARTMENT]
		);
		$groupIds = $ids[AccessCode::TYPE_SOCNETGROUP];
		$departmentIds = $ids[AccessCode::TYPE_DEPARTMENT];

		$existingGroupIdSet = [];
		if (!empty($groupIds))
		{
			$existingGroupIdSet = array_flip($this->groupService->getExistingGroupIds($groupIds));
		}

		$existingDepartmentIdSet = [];
		if (!empty($departmentIds))
		{
			$existingDepartmentIdSet = array_flip($this->departmentService->getExistingDepartmentIds($departmentIds));
		}

		$result = [];
		foreach ($accessCodesArray as $code)
		{
			$accessCode = new AccessCode($code);
			$codeType = $accessCode->getEntityType();
			$codeId = $accessCode->getEntityId();

			if ($codeType === AccessCode::TYPE_USER || $code === 'UA')
			{
				$result[] = $code;
				continue;
			}

			if ($codeType === AccessCode::TYPE_SOCNETGROUP && isset($existingGroupIdSet[$codeId]))
			{
				$result[] = $code;
				continue;
			}

			if ($codeType === AccessCode::TYPE_DEPARTMENT && isset($existingDepartmentIdSet[$codeId]))
			{
				$result[] = $code;
			}
		}

		return implode(',', $result);
	}

	public function getAvatarIdByRoleId(int $roleId, string $imageSize): ?int
	{
		return $this->resolveAvatarFileId($this->roleRepository->getAvatarByRoleId($roleId), $imageSize);
	}

	private function resolveAvatarFileId(array|bool $roleData, string $imageSize): ?int
	{
		if (isset($roleData['AVATAR']['fileIds']))
		{
			return $roleData['AVATAR']['fileIds'][$imageSize];
		}

		if (isset($roleData['AVATAR']['small']))
		{
			$paths = explode('/', $roleData['AVATAR']['small']);
			$fileName = $paths[array_key_last($paths)];

			return (int)CFile::GetList([],
				[
					'MODULE_ID' => 'ai',
					'FILE_NAME' => $fileName,
				])
				->Fetch()['ID'];
		}

		return null;
	}

	public function getAvatarByRoleId(int $roleId, string $avatarSize, string $hash): BFile
	{
		$roleData = $this->roleRepository->getAvatarByRoleId($roleId);
		$roleHash = (string)($roleData['HASH'] ?? '');
		$isHashValid = $hash !== '' && $roleHash !== '' && hash_equals($roleHash, $hash);

		if ($isHashValid && ($fileId = $this->resolveAvatarFileId($roleData, $avatarSize)))
		{
			return BFile::createByFileId($fileId)->showInline(true);
		}

		return BFile::createByFileData(CFile::MakeFileArray(static::DEFAULT_AVATAR_PATH))->showInline(true);
	}

	public function getAvatarLink(int $roleId, RoleAvatarSize $imageSize, string $hash): string
	{
		$urlManager = UrlManager::getInstance();
		$avatarUrl = $urlManager->createByController(
			new ShareRole(), 'showAvatar',
			[
				'roleId' => $roleId,
				'avatarSize' => $imageSize->value,
				'cb' => $hash,
			],
			true
		);

		return (string)$avatarUrl;
	}

	private function resizeAndSaveAvatar(array $file): array
	{
		$fileIds = [];

		foreach (self::IMAGE_SIZES as $sizeName => $dimension)
		{
			CFile::ResizeImage($file, ['width' => $dimension, 'height' => $dimension], BX_RESIZE_IMAGE_EXACT);
			$fileIds[$sizeName] = CFile::SaveFile($file, 'ai', true);
		}

		return $fileIds;
	}

	public function changeActivateRole(int $roleId, bool $needActivate, int $userId): void
	{
		$this->roleRepository->changeActivateRole($roleId, $needActivate, $userId);
	}

	public function getRoleIdByCode(string $code): ?int
	{
		$roleData = $this->roleRepository->getByCode($code);

		if (empty($roleData['ID']))
		{
			return null;
		}

		return (int)$roleData['ID'];
	}

	public function getRoleIdInAccessibleList(int $userId, int $roleId, ?bool $ignoreDelete = null): ?int
	{
		$data = $this->roleRepository->getRoleIdInAccessibleList($userId, $roleId, $ignoreDelete);
		if (empty($data))
		{
			return null;
		}

		return (int)$data['ID'];
	}

	public function changeActivateRoles(array $roleIds, bool $needActivate, int $userId): Result
	{
		return $this->roleRepository->changeActivateRoles($roleIds, $needActivate, $userId);
	}

	public function getMainRoleDataByCodes(array $roleCodes): array
	{
		$rolesData = $this->roleRepository->getByRoleCodes($roleCodes);

		$result = [];
		foreach ($rolesData as $roleData)
		{
			$result[] = [(int)$roleData['ID'], $roleData['IS_SYSTEM'] === 'Y'];
		}

		return $result;
	}

	/**
	 * @param int[] $roleIds
	 * @return array<int, int> role id => author id
	 */
	public function getAuthorIdsByRoleIds(array $roleIds): array
	{
		return $this->roleRepository->getAuthorIdsByRoleIds($roleIds);
	}

	public function addTranslateNames(int $roleId, array $names, bool $needDeleteOld = false): void
	{
		if ($needDeleteOld)
		{
			$this->translateNameRepository->deleteByRoleId($roleId);
		}

		if (!empty($names))
		{
			$this->translateNameRepository->addNamesForRole($roleId, $names);
		}
	}

	public function addTranslateDescriptions(int $roleId, array $descriptions, bool $needDeleteOld = false): void
	{
		if ($needDeleteOld)
		{
			$this->translateDescriptionRepository->deleteByRoleId($roleId);
		}

		if (!empty($descriptions))
		{
			$this->translateDescriptionRepository->addDescriptionsForRole($roleId, $descriptions);
		}
	}

	private static function getPromptService(): PromptService
	{
		return Container::init()->getItem(PromptService::class);
	}
}
