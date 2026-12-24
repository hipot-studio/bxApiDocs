# NodeMemberService — членство по подзапросу состава

Три метода `NodeMemberService` читают членство в оргструктуре для набора сущностей, который
вызывающий модуль задаёт не массивом id, а своим ORM-запросом. Набор не выгружается в PHP
и не передаётся списком `IN (1, 2, …)`: humanresources встраивает запрос потребителя в свой SQL.
Стоимость ответа поэтому не растёт с размером набора на стороне PHP.

Типовой потребитель — модуль со своим составом пользователей (сотрудники офиса, участники
проекта), которому нужны вкладки по отделам и постраничный список вкладки.

## Получение сервиса

```php
use Bitrix\HumanResources\Public\Service\Container;

$nodeMemberService = Container::getNodeMemberService();
```

## Общие правила

- **Фильтры членства** — те же, что у `findAllByEntityIds`: тип сущности `$memberEntityType`
  (по умолчанию `USER`), только активное членство, узел в структуре `$structureId`, тип узла
  из `$nodeTypes` (по умолчанию `[DEPARTMENT]`), активность узла `$nodeActiveFilter`
  (по умолчанию `ONLY_GLOBAL_ACTIVE`).
- **Виртуальные пользователи** не отсекаются: если они не нужны, исключите их в своём запросе
  (например, условием `REAL_USER` для `UserTable`).
- **Кеша нет.** Результат зависит от чужой таблицы, на которую у humanresources нет тега
  инвалидации, поэтому `setCacheTtl` на эти запросы не ставится.
- **Права не проверяются.** Право на просмотр структуры проверяет вызывающая сторона.
- **SQL переносимый**: без row-constructor, без `NOT IN (подзапрос)`, без оконных функций —
  работает на MySQL 5.6+ и PostgreSQL 11+.

## Требования к подзапросу состава

`Query $entityIdQuery` выбирает **ровно одну колонку** — id сущности:

```php
$userIdQuery = UserTable::query()
	->setSelect(['ID'])
	->where('ACTIVE', true)
;
```

humanresources встраивает его как `ENTITY_ID IN (<подзапрос>)` и не меняет: не добавляет
выборку, порядок и лимит. Порядок и `LIMIT` в самом подзапросе не ставьте — MySQL не допускает
`LIMIT` в подзапросе `IN`.

## `findNodeIdsByEntityQuery(...): int[]`

```php
public function findNodeIdsByEntityQuery(
	Query $entityIdQuery,
	int $structureId,
	MemberEntityType $memberEntityType = MemberEntityType::USER,
	array $nodeTypes = [NodeEntityType::DEPARTMENT],
	NodeActiveFilter $nodeActiveFilter = NodeActiveFilter::ONLY_GLOBAL_ACTIVE,
): array
```

Id узлов, в которых есть активное членство хотя бы одной сущности из подзапроса. Без повторов,
по возрастанию. Сущность из нескольких узлов учитывается в каждом. Один SQL-запрос с `GROUP BY`
по узлу: в PHP приходит по строке на узел. `$structureId < 1` — пустой массив без запроса.

## `findEntityIdsPageInNodeByEntityQuery(...): int[]`

```php
public function findEntityIdsPageInNodeByEntityQuery(
	Query $entityIdQuery,
	int $nodeId,
	int $structureId,
	int $afterEntityId,
	int $limit,
	MemberEntityType $memberEntityType = MemberEntityType::USER,
	array $nodeTypes = [NodeEntityType::DEPARTMENT],
	NodeActiveFilter $nodeActiveFilter = NodeActiveFilter::ONLY_GLOBAL_ACTIVE,
): array
```

Keyset-страница id сущностей из подзапроса, активных в узле `$nodeId`: id больше
`$afterEntityId`, по возрастанию, не больше `$limit`. Первая страница — `$afterEntityId = 0`,
следующая — с последним id предыдущей.

- Узел проверяется теми же фильтрами: узел другой структуры, другого типа или отсеянный
  по активности даёт пустую страницу.
- `$limit < 1`, `$nodeId < 1` или `$structureId < 1` — пустая страница без запроса.
- Признак «есть ещё» метод не возвращает: запросите `$limit + 1` и отрежьте лишнюю строку.

## `getMembershipCondition(...): ConditionTree`

```php
public function getMembershipCondition(
	Query $ownerQuery,
	string $entityIdField,
	int $structureId,
	?array $nodeIds = null,
	MemberEntityType $memberEntityType = MemberEntityType::USER,
	array $nodeTypes = [NodeEntityType::DEPARTMENT],
	NodeActiveFilter $nodeActiveFilter = NodeActiveFilter::ONLY_GLOBAL_ACTIVE,
): ConditionTree
```

Условие для запроса потребителя: у строки есть активное членство в структуре, а при заданном
`$nodeIds` — в одном из этих узлов. Строится одним коррелированным `EXISTS` по колонке поля
`$entityIdField` под базовым алиасом `$ownerQuery` (`$ownerQuery->getInitAlias()`).

- `$entityIdField` — скалярное поле-колонка **основной** сущности `$ownerQuery`
  (`USER_ID`, а не `USER.ID`). Иначе — `Bitrix\Main\ArgumentException`.
- Отрицание — `->negative()` на стороне вызывающего, получается `NOT EXISTS`.
  `NOT IN (подзапрос)` не используется: PostgreSQL 11 не превращает его в anti-join.
- `OR` и вложенность собирает вызывающий из `ConditionTree`.
- `$nodeIds = []` — условие, ложное для всех строк; его отрицание истинно для всех.
- Условие привязано к алиасу `$ownerQuery`: добавляйте его в тот же запрос, для которого
  строили, и не меняйте его базовый алиас после построения.

## Пример: вкладки отделов по составу офиса

```php
use Bitrix\HumanResources\Public\Service\Container;
use Bitrix\Main\ORM\Query\Filter\ConditionTree;

$nodeMemberService = Container::getNodeMemberService();

// Состав — свой запрос модуля, одна колонка id пользователя.
$staffQuery = OfficeEmployeeTable::query()
	->setSelect(['USER_ID'])
	->where('OFFICE_ID', $officeId)
;

// Вкладки: отделы, в которых есть кто-то из состава.
$departmentIds = $nodeMemberService->findNodeIdsByEntityQuery($staffQuery, $structureId);

// Страница вкладки отдела: 20 строк и признак «есть ещё».
$ids = $nodeMemberService->findEntityIdsPageInNodeByEntityQuery(
	$staffQuery,
	$departmentId,
	$structureId,
	$afterUserId,
	21,
);
$hasMore = count($ids) > 20;
$ids = array_slice($ids, 0, 20);

// Корневая вкладка: прямые участники корня или сотрудники без отдела.
$pageQuery = OfficeEmployeeTable::query()
	->setSelect(['USER_ID'])
	->where('OFFICE_ID', $officeId)
	->where('USER_ID', '>', $afterUserId)
	->setOrder(['USER_ID' => 'ASC'])
	->setLimit(21)
;
$pageQuery->where(
	(new ConditionTree())
		->logic(ConditionTree::LOGIC_OR)
		->where($nodeMemberService->getMembershipCondition($pageQuery, 'USER_ID', $structureId, [$rootId]))
		->where($nodeMemberService->getMembershipCondition($pageQuery, 'USER_ID', $structureId)->negative())
);
```

## Тесты

- `humanresources/tests/Public/Service/NodeMemberEntityQueryTest.php` — агрегат узлов
  и keyset-страница узла.
- `humanresources/tests/Public/Service/NodeMemberConditionTest.php` — условие членства,
  отрицание, `OR`, пустой список узлов, поле не-колонка.
