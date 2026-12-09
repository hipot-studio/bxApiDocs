<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Integration\UI\EntitySelector;

use Bitrix\Bizproc\Internal\Access\Permission\PermissionDictionary;
use Bitrix\Bizproc\Internal\Access\Service\TemplateAuthorshipProvider;
use Bitrix\Bizproc\Internal\Container;
use Bitrix\Bizproc\Workflow\Template\Entity\WorkflowTemplateTable;
use Bitrix\Main\Entity\Query;
use Bitrix\Main\EO_User_Collection;
use Bitrix\Main\ORM\Fields\Relations\Reference;
use Bitrix\Main\ORM\Query\Filter;
use Bitrix\Main\ORM\Query\Join;
use Bitrix\Main\Search\Content;
use Bitrix\Main\UserAccessTable;
use Bitrix\Main\UserIndexTable;
use Bitrix\Main\UserTable;

/**
 * The template editor's candidate query, narrowed to active real users who may publish.
 */
final class TemplatePublisherProvider extends TemplateEditorProvider
{
	public const SUBSTITUTE_ENTITY_ID = 'bizproc-template-publisher';

	protected static function isFeatureEnabled(): bool
	{
		return true;
	}

	protected static function isEmployee(int $userId): bool
	{
		// The sender is authorized by canEdit, regardless of department membership.
		return $userId > 0;
	}

	protected static function getBaseUserQuery(array $options): Query
	{
		// The parent pins employee-only options, so both internal and external editors need this query.
		$fields = [
			'ID', 'ACTIVE', 'LAST_NAME', 'NAME', 'SECOND_NAME', 'LOGIN', 'EMAIL', 'TITLE',
			'PERSONAL_GENDER', 'PERSONAL_PHOTO', 'WORK_POSITION', 'CONFIRM_CODE', 'EXTERNAL_AUTH_ID',
		];
		foreach ($options['selectFields'] ?? [] as $field)
		{
			if (is_string($field) && isset(self::getAllowedFields()[$field]))
			{
				$fields[] = self::getAllowedFields()[$field];
			}
		}
		$query = UserTable::query()->setSelect(array_unique($fields))
			->where('ACTIVE', 'Y')
			->where('REAL_USER', 'expr', true)
		;
		if (!empty($options['searchQuery']) && is_string($options['searchQuery']))
		{
			$query->registerRuntimeField(new Reference(
				'USER_INDEX',
				UserIndexTable::class,
				Join::on('this.ID', 'ref.USER_ID'),
				['join_type' => Join::TYPE_INNER],
			));
			$query->whereMatch(
				'USER_INDEX.SEARCH_USER_CONTENT',
				Filter\Helper::matchAgainstWildcard(Content::prepareStringToken($options['searchQuery']), '*', 1),
			);
		}
		elseif (!empty($options['searchByEmail']) && is_string($options['searchByEmail']))
		{
			$query->whereLike('EMAIL', $options['searchByEmail'] . '%');
		}
		$userIds = array_values(array_filter(array_map('intval', (array)($options['userId'] ?? []))));
		if ($userIds)
		{
			$query->whereIn('ID', $userIds);
		}
		$excludedIds = array_values(array_filter(array_map('intval', (array)($options['!userId'] ?? []))));
		if ($excludedIds)
		{
			$query->whereNotIn('ID', $excludedIds);
		}
		$query->setOrder($options['order'] ?? ['LAST_NAME' => 'asc']);
		$query->setLimit($options['limit'] ?? ($userIds ? null : 100));

		return $query;
	}

	protected static function getQuery(array $options = []): Query
	{
		$query = parent::getQuery($options);
		$templateId = (int)($options['templateId'] ?? 0);
		if ($templateId <= 0)
		{
			return $query;
		}

		$repository = Container::getAccessRepository();
		$roleIds = $repository?->getRoleIdsByPermissionValues(
			[PermissionDictionary::BIZPROC_TEMPLATE_PUBLISH],
			[$templateId, PermissionDictionary::VALUE_VARIATION_ALL],
		) ?? [];
		$accessCodes = ['G1'];
		$roleCodes = $roleIds ? $repository->getAccessCodesByRoleIds($roleIds) : [];
		foreach ($roleCodes as $codes)
		{
			$accessCodes = array_merge($accessCodes, $codes);
		}

		$holders = UserAccessTable::query()
			->setSelect(['USER_ID'])
			->whereIn('ACCESS_CODE', array_values(array_unique($accessCodes)))
			->whereNot('PROVIDER_ID', 'imchat')
		;
		$filter = Query::filter()->logic('or')->whereIn('ID', $holders);
		$ownRoleIds = $repository?->getRoleIdsByPermissionValues(
			[PermissionDictionary::BIZPROC_TEMPLATE_PUBLISH],
			[PermissionDictionary::VALUE_VARIATION_OWN],
		) ?? [];
		if ($ownRoleIds)
		{
			$row = WorkflowTemplateTable::query()
				->setSelect(['CREATED_BY'])
				->where('ID', $templateId)
				->where(TemplateAuthorshipProvider::ownScopeCondition())
				->fetch()
			;
			if ((int)($row['CREATED_BY'] ?? 0) > 0)
			{
				$filter->where('ID', (int)$row['CREATED_BY']);
			}
		}

		return $query->where($filter);
	}

	public function makeUserItems(EO_User_Collection $users, array $options = []): array
	{
		$publishers = new EO_User_Collection();
		$templateId = (int)$this->getOption('templateId', 0);
		if ($templateId <= 0)
		{
			return [];
		}

		$accessService = self::accessService();
		$userIds = [];
		foreach ($users as $user)
		{
			$userIds[] = (int)$user->getId();
		}
		$rights = $accessService->canPublishBatch($templateId, $userIds);
		foreach ($users as $user)
		{
			if (
				in_array($user->getActive(), [true, 'Y'], true)
				&& ($rights[(int)$user->getId()] ?? false)
			)
			{
				$publishers->add($user);
			}
		}

		return self::makeItems($publishers, array_merge($this->getOptions(), $options));
	}
}
