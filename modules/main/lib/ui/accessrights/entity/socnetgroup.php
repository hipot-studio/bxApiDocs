<?php
/**
 * Bitrix Framework
 * @package bitrix
 * @subpackage tasks
 * @copyright 2001-2021 Bitrix
 */

namespace Bitrix\Main\UI\AccessRights\Entity;


use Bitrix\Main\Access\AccessCode;
use Bitrix\Main\Config\Option;
use Bitrix\Main\ModuleManager;
use Bitrix\Main\ORM\Fields\ExpressionField;
use Bitrix\Main\ORM\Fields\Relations\Reference;
use Bitrix\Main\ORM\Query\Join;
use Bitrix\Socialnetwork\Helper\Workgroup;
use Bitrix\Socialnetwork\Integration\UI\EntitySelector\Config;
use Bitrix\Socialnetwork\WorkgroupSiteTable;
use Bitrix\Socialnetwork\WorkgroupTable;

class SocnetGroup extends EntityBase
{
	private static $modelsCache = [];

	public function getType(): string
	{
		return AccessCode::TYPE_SOCNETGROUP;
	}

	public function getName(): string
	{
		if ($this->model)
		{
			return $this->model->getName();
		}
		return '';
	}

	public function getUrl(): string
	{
		$groupUrlTemplate = \COption::GetOptionString("socialnetwork", "group_path_template", "/workgroups/group/#group_id#/", SITE_ID);
		return str_replace(array("#group_id#", "#GROUP_ID#"), $this->getId(), $groupUrlTemplate);
	}

	public function getAvatar(int $width = 58, int $height = 58): ?string
	{
		if (!$this->model)
		{
			return '';
		}

		if ($this->model->getImageId() > 0)
		{
			$arFile = \CFile::GetFileArray($this->model->getImageId());

			return is_array($arFile) ? $arFile['SRC'] : $this->getDefaultAvatar();
		}

		// without a picture the entity selector shows the preset icon, then the default avatar of the group type
		$avatarType = self::hasField('AVATAR_TYPE') ? (string)$this->model->get('AVATAR_TYPE') : '';
		if ($avatarType !== '' && method_exists(Workgroup::class, 'getAvatarEntitySelectorUrl'))
		{
			$avatar = Workgroup::getAvatarEntitySelectorUrl($avatarType);
			if ($avatar !== '')
			{
				return $avatar;
			}
		}

		return $this->getDefaultAvatar();
	}

	private function getDefaultAvatar(): string
	{
		if (!self::hasField('TYPE') || !method_exists(Config::class, 'getProjectAvatarTypes'))
		{
			return '';
		}

		$avatars = Config::getProjectAvatarTypes();
		// a literal, not Item\Workgroup\Type::Collab: the enum may be missing in an older socialnetwork
		if ($this->model->get('TYPE') === 'collab')
		{
			return $avatars['collab'];
		}

		return $this->isExtranet() ? $avatars['extranet'] : $avatars['default'];
	}

	private function isExtranet(): bool
	{
		return self::getExtranetSiteId() !== '' && (int)$this->model->get('EXTRANET_GROUP_ID') > 0;
	}

	private static function getExtranetSiteId(): string
	{
		$extranetSiteId = (string)Option::get('extranet', 'extranet_site');

		return $extranetSiteId !== '' && ModuleManager::isModuleInstalled('extranet') ? $extranetSiteId : '';
	}

	/**
	 * The fields appeared in socialnetwork later than this class, and main is updated separately.
	 */
	private static function hasField(string $name): bool
	{
		return WorkgroupTable::getEntity()->hasField($name);
	}

	protected function loadModel()
	{
		if (!$this->model)
		{
			if (array_key_exists($this->id, self::$modelsCache))
			{
				$this->model = self::$modelsCache[$this->id];
			}
			else
			{
				// the extranet binding is read in the same query: the default avatar of the group depends on it
				$extranetSiteId = self::getExtranetSiteId();
				$this->model = WorkgroupTable::getList([
					'select' => [
						'ID',
						'NAME',
						'IMAGE_ID',
						...array_filter(['AVATAR_TYPE', 'TYPE'], self::hasField(...)),
						...($extranetSiteId !== '' ? ['EXTRANET_GROUP_ID'] : []),
					],
					'filter' => [
						'=ID' => $this->id,
					],
					'runtime' => $extranetSiteId !== ''
						? [
							(new Reference(
								'EXTRANET_SITE',
								WorkgroupSiteTable::class,
								Join::on('this.ID', 'ref.GROUP_ID')->where('ref.SITE_ID', $extranetSiteId),
							))->configureJoinType(Join::TYPE_LEFT),
							new ExpressionField('EXTRANET_GROUP_ID', '%s', 'EXTRANET_SITE.GROUP_ID'),
						]
						: [],
					'limit' => 1,
				])->fetchObject();

				self::$modelsCache[$this->id] = $this->model;
			}
		}
	}
}
