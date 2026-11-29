<?php

namespace Bitrix\Superset\Internal\Services;

final class FilterDatasetCatalog
{
	public const COMPANY_STRUCTURE = 'system_filter_company_structure';
	public const DEPARTMENT_USERS = 'system_filter_department_users';
	public const COMPANY_STRUCTURE_FILTER_DATASETS = [
		self::COMPANY_STRUCTURE,
		self::DEPARTMENT_USERS,
	];

	private const ADMIN_OWNER_ID = 1;
	private const SCHEMA = 'bitrix24';

	public static function getAll(): array
	{
		return [
			[
				'schema' => self::SCHEMA,
				'table_name' => 'system_filter_tasks_flow',
				'sql' => 'select id as flow_id, name as flow_name from flow',
				'owners' => [self::ADMIN_OWNER_ID],
				'source_tables' => ['flow'],
			],
			[
				'schema' => self::SCHEMA,
				'table_name' => 'system_filter_bizproc_workflow_template',
				'sql' => 'select id as workflow_template_id, name as workflow_template_name from bizproc_workflow_template',
				'owners' => [self::ADMIN_OWNER_ID],
				'source_tables' => ['bizproc_workflow_template'],
			],
			[
				'schema' => self::SCHEMA,
				'table_name' => self::DEPARTMENT_USERS,
				'sql' => <<<SQL
					WITH list_department AS (
					{% if company_structure_full_access is defined %}
					{% set full_structure = company_structure_full_access() %}
					{% set _ = cache_key_wrapper(
						'company_structure_scope:all' if full_structure else 'company_structure_scope:limited'
					) %}
					{% else %}
					{% set full_structure = false %}
					{% endif %}
					SELECT rel.child_id, rel.parent_id, str.head_id
					FROM org_structure_relation rel
					JOIN org_structure str ON rel.parent_id = str.id
					WHERE str.active = 'Y' AND str.type='DEPARTMENT' AND
					{% if full_structure %}
					1=1
					{% elif url_param('current_user') is not none %}
					(CONTAINS(str.head_id, CAST({{ url_param('current_user') | int }} AS VARCHAR))
					OR
					(NOT CONTAINS(str.head_id, CAST({{ url_param('current_user') | int }} AS VARCHAR))
					AND cast(rel.parent_id as VARCHAR) IN (SELECT department_id FROM user WHERE id = {{ url_param('current_user') | int }})
					AND rel.depth = 0
					)
					)
					{% else %}
					1=1
					{% endif %}
					)
					SELECT
						u.id,
						u.name,
						dept_value AS department_id,
						dep.parent_id AS parent_id
					FROM user u
					CROSS JOIN UNNEST(SPLIT(u.department_ids, ',')) AS t(dept_value)
					JOIN list_department dep
						ON CAST(TRIM(t.dept_value) AS INT) = dep.child_id
					WHERE
						u.active = 'Y'
						AND u.department_ids IS NOT NULL
						AND u.department_ids != ''
					AND TRIM(t.dept_value) != ''
					SQL,
				'owners' => [self::ADMIN_OWNER_ID],
				'source_tables' => ['org_structure_relation', 'org_structure', 'user'],
			],
			[
				'schema' => self::SCHEMA,
				'table_name' => self::COMPANY_STRUCTURE,
				'sql' => <<<SQL
					WITH list_department AS (
						{% if company_structure_full_access is defined %}
						{% set full_structure = company_structure_full_access() %}
						{% set _ = cache_key_wrapper(
							'company_structure_scope:all' if full_structure else 'company_structure_scope:limited'
						) %}
						{% else %}
						{% set full_structure = false %}
						{% endif %}
						SELECT rel.id, rel.child_id, rel.child_node_name, rel.depth, rel.parent_id, rel.parent_node_name, str.type
						FROM org_structure_relation rel
						LEFT JOIN org_structure str ON rel.parent_id = str.id
						WHERE str.active = 'Y' AND str.type = 'DEPARTMENT' AND
						{% if full_structure %}
						1=1
						{% elif url_param('current_user') is not none %}
						(CONTAINS(str.head_id, CAST({{ url_param('current_user') | int }} AS VARCHAR))
						OR
						(NOT CONTAINS(str.head_id, CAST({{ url_param('current_user') | int }} AS VARCHAR))
						AND cast(rel.parent_id as VARCHAR) IN (SELECT department_id FROM user WHERE id = {{ url_param('current_user') | int }})
						AND rel.depth = 0)
						)
						{% else %}
						1=1
						{% endif %}
					)
					SELECT
					CONCAT('department_', CAST(id AS VARCHAR)) AS id,
					CASE
						WHEN (SELECT min(parent_id) FROM list_department WHERE depth = 0) = id THEN NULL
						WHEN parent_id IS NOT NULL THEN CONCAT('department_', CAST(parent_id AS VARCHAR))
						ELSE NULL
					END AS parent_id,
					name, 'department' AS type, id AS department_id_raw, NULL AS user_id_raw
					FROM org_structure
					WHERE type = 'DEPARTMENT' AND
					id IN (SELECT DISTINCT child_id FROM list_department)

					UNION ALL

					SELECT
					CONCAT('user_', CAST(id AS VARCHAR)) AS id,
					CONCAT('department_', CAST(trim(dept_value) AS VARCHAR)) AS parent_id,
					name,
					'user' AS type,
					NULL AS department_id_raw,
					id AS user_id_raw
					FROM user
					CROSS JOIN UNNEST(SPLIT(department_ids, ',')) AS t(dept_value)
					WHERE active = 'Y'
					AND name IS NOT NULL AND name != ''
					AND department_id IS NOT NULL AND department_id != ''
					AND trim(dept_value) != ''
					AND CAST(trim(dept_value) AS INT) IN (SELECT DISTINCT child_id FROM list_department)
					SQL,
				'owners' => [self::ADMIN_OWNER_ID],
				'source_tables' => ['org_structure_relation', 'org_structure', 'user'],
			],
		];
	}

	public static function getSql(string $tableName): ?string
	{
		return self::find($tableName)['sql'] ?? null;
	}

	public static function getSchema(string $tableName): ?string
	{
		return self::find($tableName)['schema'] ?? null;
	}

	private static function find(string $tableName): ?array
	{
		foreach (self::getAll() as $dataset)
		{
			if ($dataset['table_name'] === $tableName)
			{
				return $dataset;
			}
		}

		return null;
	}
}
