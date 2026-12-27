<?php

declare(strict_types=1);

namespace Netgen\Layouts\Persistence\Exponential\Handler;

use Netgen\Layouts\Exception\NotFoundException;
use Netgen\Layouts\Exception\Persistence\ReadOnlyStorageException;
use Netgen\Layouts\Persistence\Exponential\Gateway;
use Netgen\Layouts\Persistence\Exponential\IdentifierMap;
use Netgen\Layouts\Persistence\Exponential\RuleMatcher;
use Netgen\Layouts\Persistence\Exponential\UuidFactory;
use Netgen\Layouts\Persistence\Handler\LayoutResolverHandlerInterface;
use Netgen\Layouts\Persistence\Values\Layout\Layout;
use Netgen\Layouts\Persistence\Values\LayoutResolver\Condition;
use Netgen\Layouts\Persistence\Values\LayoutResolver\ConditionCreateStruct;
use Netgen\Layouts\Persistence\Values\LayoutResolver\ConditionUpdateStruct;
use Netgen\Layouts\Persistence\Values\LayoutResolver\Rule;
use Netgen\Layouts\Persistence\Values\LayoutResolver\RuleCondition;
use Netgen\Layouts\Persistence\Values\LayoutResolver\RuleCreateStruct;
use Netgen\Layouts\Persistence\Values\LayoutResolver\RuleGroup;
use Netgen\Layouts\Persistence\Values\LayoutResolver\RuleGroupCondition;
use Netgen\Layouts\Persistence\Values\LayoutResolver\RuleGroupCreateStruct;
use Netgen\Layouts\Persistence\Values\LayoutResolver\RuleGroupMetadataUpdateStruct;
use Netgen\Layouts\Persistence\Values\LayoutResolver\RuleGroupUpdateStruct;
use Netgen\Layouts\Persistence\Values\LayoutResolver\RuleMetadataUpdateStruct;
use Netgen\Layouts\Persistence\Values\LayoutResolver\RuleUpdateStruct;
use Netgen\Layouts\Persistence\Values\LayoutResolver\Target;
use Netgen\Layouts\Persistence\Values\LayoutResolver\TargetCreateStruct;
use Netgen\Layouts\Persistence\Values\LayoutResolver\TargetUpdateStruct;
use Netgen\Layouts\Persistence\Values\Value;
use Ramsey\Uuid\UuidInterface;

use function array_filter;
use function array_keys;
use function array_map;
use function array_reverse;
use function array_slice;
use function array_unique;
use function array_values;
use function count;
use function is_int;
use function sprintf;

/**
 * Reads the layout resolver rules made in Exponential Layouts from its own tables.
 *
 * Exponential has no rule groups and no drafts of rules, so all rules are published and belong to the root group.
 * Rules of layouts which are not made for the site are left out.
 */
final class LayoutResolverHandler implements LayoutResolverHandlerInterface
{
    private const ROOT_GROUP_ID = 1;

    private Gateway $gateway;

    private IdentifierMap $identifierMap;

    private RuleMatcher $ruleMatcher;

    public function __construct(Gateway $gateway, IdentifierMap $identifierMap, RuleMatcher $ruleMatcher)
    {
        $this->gateway = $gateway;
        $this->identifierMap = $identifierMap;
        $this->ruleMatcher = $ruleMatcher;
    }

    public function loadRule($ruleId, int $status): Rule
    {
        $ruleId = $ruleId instanceof UuidInterface ? $ruleId->toString() : $ruleId;
        $rule = $this->findRule($ruleId, $status);

        if ($rule === null) {
            throw new NotFoundException('rule', $ruleId);
        }

        return $rule;
    }

    public function loadRuleGroup($ruleGroupId, int $status): RuleGroup
    {
        $ruleGroupId = $ruleGroupId instanceof UuidInterface ? $ruleGroupId->toString() : $ruleGroupId;

        if (!$this->ruleGroupExists($ruleGroupId, $status)) {
            throw new NotFoundException('rule group', $ruleGroupId);
        }

        return RuleGroup::fromArray(
            [
                'id' => self::ROOT_GROUP_ID,
                'uuid' => RuleGroup::ROOT_UUID,
                'status' => Value::STATUS_PUBLISHED,
                'depth' => 0,
                'path' => '/' . self::ROOT_GROUP_ID . '/',
                'parentId' => null,
                'parentUuid' => null,
                'name' => 'Root',
                'description' => '',
                'enabled' => true,
                'priority' => 0,
            ],
        );
    }

    public function loadRulesForLayout(Layout $layout, int $offset = 0, ?int $limit = null, bool $ascending = false): array
    {
        return $this->slice($this->loadLayoutRules($layout), $offset, $limit, $ascending);
    }

    public function getRuleCountForLayout(Layout $layout): int
    {
        return count($this->loadLayoutRules($layout));
    }

    public function loadRulesFromGroup(RuleGroup $ruleGroup, int $offset = 0, ?int $limit = null, bool $ascending = false): array
    {
        return $this->slice($this->loadGroupRules($ruleGroup), $offset, $limit, $ascending);
    }

    public function getRuleCountFromGroup(RuleGroup $ruleGroup): int
    {
        return count($this->loadGroupRules($ruleGroup));
    }

    public function loadRuleGroups(RuleGroup $ruleGroup, int $offset = 0, ?int $limit = null, bool $ascending = false): array
    {
        return [];
    }

    public function getRuleGroupCount(RuleGroup $ruleGroup): int
    {
        return 0;
    }

    public function matchRules(RuleGroup $ruleGroup, string $targetType, $targetValue): array
    {
        $exponentialTypes = $this->identifierMap->getExponentialTargetTypes($targetType);
        if ($ruleGroup->id !== self::ROOT_GROUP_ID || count($exponentialTypes) === 0) {
            return [];
        }

        $matchedIds = [];
        foreach ($this->gateway->loadEnabledRulesByTargetTypes($exponentialTypes) as $row) {
            if ($this->ruleMatcher->matches((string) $row['target_type'], (string) $row['target_value'], $targetValue)) {
                $matchedIds[(int) $row['id']] = true;
            }
        }

        // The platform ignores the conditions it does not know, while a rule with such condition never applies in
        // Exponential. Without this, a layout made for some of the pages would be shown on all of them.
        foreach ($this->gateway->loadRuleConditions(array_keys($matchedIds)) as $ruleId => $conditionRows) {
            foreach ($conditionRows as $conditionRow) {
                if ($this->identifierMap->getConditionType((string) $conditionRow['condition_type']) === null) {
                    unset($matchedIds[$ruleId]);
                }
            }
        }

        if (count($matchedIds) === 0) {
            return [];
        }

        return array_values(
            array_filter(
                $this->loadRules(),
                static fn (Rule $rule): bool => isset($matchedIds[$rule->id]),
            ),
        );
    }

    public function loadTarget($targetId, int $status): Target
    {
        $targetId = $targetId instanceof UuidInterface ? $targetId->toString() : $targetId;
        $numericId = is_int($targetId) ? $targetId : UuidFactory::getId(UuidFactory::TYPE_TARGET, $targetId);

        $row = $numericId !== null && $status === Value::STATUS_PUBLISHED ? $this->gateway->loadTarget($numericId) : null;
        if ($row === null) {
            throw new NotFoundException('target', $targetId);
        }

        return $this->mapTarget($row);
    }

    public function loadRuleTargets(Rule $rule): array
    {
        return array_map(
            fn (array $row): Target => $this->mapTarget($row),
            $this->gateway->loadRuleTargets($rule->id),
        );
    }

    public function getRuleTargetCount(Rule $rule): int
    {
        return count($this->gateway->loadRuleTargets($rule->id));
    }

    public function loadRuleCondition($conditionId, int $status): RuleCondition
    {
        $conditionId = $conditionId instanceof UuidInterface ? $conditionId->toString() : $conditionId;
        $numericId = is_int($conditionId) ? $conditionId : UuidFactory::getId(UuidFactory::TYPE_CONDITION, $conditionId);

        $row = $numericId !== null && $status === Value::STATUS_PUBLISHED ? $this->gateway->loadCondition($numericId) : null;
        if ($row === null) {
            throw new NotFoundException('condition', $conditionId);
        }

        return $this->mapCondition($row);
    }

    public function loadRuleGroupCondition($conditionId, int $status): RuleGroupCondition
    {
        throw new NotFoundException('condition', $conditionId instanceof UuidInterface ? $conditionId->toString() : $conditionId);
    }

    public function loadRuleConditions(Rule $rule): array
    {
        return array_map(
            fn (array $row): RuleCondition => $this->mapCondition($row),
            $this->gateway->loadRuleConditions([$rule->id])[$rule->id] ?? [],
        );
    }

    public function loadRuleGroupConditions(RuleGroup $ruleGroup): array
    {
        return [];
    }

    public function ruleExists($ruleId, ?int $status = null): bool
    {
        $ruleId = $ruleId instanceof UuidInterface ? $ruleId->toString() : $ruleId;

        return $this->findRule($ruleId, $status ?? Value::STATUS_PUBLISHED) !== null;
    }

    public function ruleGroupExists($ruleGroupId, ?int $status = null): bool
    {
        $ruleGroupId = $ruleGroupId instanceof UuidInterface ? $ruleGroupId->toString() : $ruleGroupId;

        return ($status === null || $status === Value::STATUS_PUBLISHED)
            && ($ruleGroupId === self::ROOT_GROUP_ID || $ruleGroupId === RuleGroup::ROOT_UUID);
    }

    public function createRule(RuleCreateStruct $ruleCreateStruct, RuleGroup $targetGroup): Rule
    {
        throw ReadOnlyStorageException::cannotWrite('createRule');
    }

    public function updateRule(Rule $rule, RuleUpdateStruct $ruleUpdateStruct): Rule
    {
        throw ReadOnlyStorageException::cannotWrite('updateRule');
    }

    public function updateRuleMetadata(Rule $rule, RuleMetadataUpdateStruct $ruleUpdateStruct): Rule
    {
        throw ReadOnlyStorageException::cannotWrite('updateRuleMetadata');
    }

    public function copyRule(Rule $rule, RuleGroup $targetGroup): Rule
    {
        throw ReadOnlyStorageException::cannotWrite('copyRule');
    }

    public function moveRule(Rule $rule, RuleGroup $targetGroup, ?int $newPriority = null): Rule
    {
        throw ReadOnlyStorageException::cannotWrite('moveRule');
    }

    public function createRuleStatus(Rule $rule, int $newStatus): Rule
    {
        throw ReadOnlyStorageException::cannotWrite('createRuleStatus');
    }

    public function deleteRule(int $ruleId, ?int $status = null): void
    {
        throw ReadOnlyStorageException::cannotWrite('deleteRule');
    }

    public function createRuleGroup(RuleGroupCreateStruct $ruleGroupCreateStruct, ?RuleGroup $parentGroup = null): RuleGroup
    {
        throw ReadOnlyStorageException::cannotWrite('createRuleGroup');
    }

    public function updateRuleGroup(RuleGroup $ruleGroup, RuleGroupUpdateStruct $ruleGroupUpdateStruct): RuleGroup
    {
        throw ReadOnlyStorageException::cannotWrite('updateRuleGroup');
    }

    public function updateRuleGroupMetadata(RuleGroup $ruleGroup, RuleGroupMetadataUpdateStruct $ruleGroupUpdateStruct): RuleGroup
    {
        throw ReadOnlyStorageException::cannotWrite('updateRuleGroupMetadata');
    }

    public function copyRuleGroup(RuleGroup $ruleGroup, RuleGroup $targetGroup, bool $copyChildren = false): RuleGroup
    {
        throw ReadOnlyStorageException::cannotWrite('copyRuleGroup');
    }

    public function moveRuleGroup(RuleGroup $ruleGroup, RuleGroup $targetGroup, ?int $newPriority = null): RuleGroup
    {
        throw ReadOnlyStorageException::cannotWrite('moveRuleGroup');
    }

    public function createRuleGroupStatus(RuleGroup $ruleGroup, int $newStatus): RuleGroup
    {
        throw ReadOnlyStorageException::cannotWrite('createRuleGroupStatus');
    }

    public function deleteRuleGroup(int $ruleGroupId, ?int $status = null): void
    {
        throw ReadOnlyStorageException::cannotWrite('deleteRuleGroup');
    }

    public function addTarget(Rule $rule, TargetCreateStruct $targetCreateStruct): Target
    {
        throw ReadOnlyStorageException::cannotWrite('addTarget');
    }

    public function updateTarget(Target $target, TargetUpdateStruct $targetUpdateStruct): Target
    {
        throw ReadOnlyStorageException::cannotWrite('updateTarget');
    }

    public function deleteTarget(Target $target): void
    {
        throw ReadOnlyStorageException::cannotWrite('deleteTarget');
    }

    public function addRuleCondition(Rule $rule, ConditionCreateStruct $conditionCreateStruct): RuleCondition
    {
        throw ReadOnlyStorageException::cannotWrite('addRuleCondition');
    }

    public function addRuleGroupCondition(RuleGroup $ruleGroup, ConditionCreateStruct $conditionCreateStruct): RuleGroupCondition
    {
        throw ReadOnlyStorageException::cannotWrite('addRuleGroupCondition');
    }

    public function updateCondition(Condition $condition, ConditionUpdateStruct $conditionUpdateStruct): Condition
    {
        throw ReadOnlyStorageException::cannotWrite('updateCondition');
    }

    public function deleteCondition(Condition $condition): void
    {
        throw ReadOnlyStorageException::cannotWrite('deleteCondition');
    }

    /**
     * @param int|string $ruleId
     */
    private function findRule($ruleId, int $status): ?Rule
    {
        if ($status !== Value::STATUS_PUBLISHED) {
            return null;
        }

        foreach ($this->loadRules() as $rule) {
            if ($rule->id === $ruleId || $rule->uuid === $ruleId) {
                return $rule;
            }
        }

        return null;
    }

    /**
     * Returns all rules made for the site, in the order in which Exponential tries them.
     *
     * @return \Netgen\Layouts\Persistence\Values\LayoutResolver\Rule[]
     */
    private function loadRules(): array
    {
        $layoutUuids = [];
        $layoutNames = [];
        foreach ($this->gateway->loadLayouts() as $layoutRow) {
            $layoutUuids[(int) $layoutRow['id']] = UuidFactory::createForLayout((string) $layoutRow['identifier']);
            $layoutNames[(string) $layoutRow['identifier']] = (string) $layoutRow['name'];
        }

        $rows = array_values(
            array_filter(
                $this->gateway->loadRules(),
                static fn (array $row): bool => (int) $row['layout_id'] === 0 || isset($layoutUuids[(int) $row['layout_id']]),
            ),
        );

        // Of two rules with the same priority, Exponential tries the newer one first. The platform sorts the rules
        // only by their priority, so the place in the order is used instead when priorities are not unique.
        $priorities = array_map(static fn (array $row): int => (int) $row['priority'], $rows);
        $isUnique = count(array_unique($priorities)) === count($priorities);

        $rules = [];
        foreach ($rows as $index => $row) {
            $activatingLayout = (string) ($row['activate_with_layout'] ?? '');

            $rules[] = Rule::fromArray(
                [
                    'id' => (int) $row['id'],
                    'uuid' => UuidFactory::create(UuidFactory::TYPE_RULE, (int) $row['id']),
                    'status' => Value::STATUS_PUBLISHED,
                    'ruleGroupId' => self::ROOT_GROUP_ID,
                    'layoutUuid' => $layoutUuids[(int) $row['layout_id']] ?? null,
                    'enabled' => (bool) $row['enabled'],
                    'priority' => $isUnique ? $priorities[$index] : count($rows) - $index,
                    'description' => $activatingLayout !== '' ?
                        sprintf(
                            'Exponential enables this rule when the layout "%s" is published.',
                            $layoutNames[$activatingLayout] ?? $activatingLayout,
                        ) :
                        '',
                ],
            );
        }

        return $rules;
    }

    /**
     * @return \Netgen\Layouts\Persistence\Values\LayoutResolver\Rule[]
     */
    private function loadLayoutRules(Layout $layout): array
    {
        return array_values(
            array_filter(
                $this->loadRules(),
                static fn (Rule $rule): bool => $rule->layoutUuid === $layout->uuid,
            ),
        );
    }

    /**
     * @return \Netgen\Layouts\Persistence\Values\LayoutResolver\Rule[]
     */
    private function loadGroupRules(RuleGroup $ruleGroup): array
    {
        return $ruleGroup->id === self::ROOT_GROUP_ID ? $this->loadRules() : [];
    }

    /**
     * @param \Netgen\Layouts\Persistence\Values\LayoutResolver\Rule[] $rules
     *
     * @return \Netgen\Layouts\Persistence\Values\LayoutResolver\Rule[]
     */
    private function slice(array $rules, int $offset, ?int $limit, bool $ascending): array
    {
        return array_slice($ascending ? array_reverse($rules) : $rules, $offset, $limit > 0 ? $limit : null);
    }

    /**
     * @param array<string, mixed> $row
     */
    private function mapTarget(array $row): Target
    {
        return Target::fromArray(
            [
                'id' => (int) $row['id'],
                'uuid' => UuidFactory::create(UuidFactory::TYPE_TARGET, (int) $row['id']),
                'status' => Value::STATUS_PUBLISHED,
                'ruleId' => (int) $row['rule_id'],
                'ruleUuid' => UuidFactory::create(UuidFactory::TYPE_RULE, (int) $row['rule_id']),
                'type' => $this->identifierMap->getTargetType((string) $row['target_type']),
                'value' => $this->ruleMatcher->normalizeTargetValue((string) $row['target_type'], (string) $row['target_value']),
            ],
        );
    }

    /**
     * @param array<string, mixed> $row
     */
    private function mapCondition(array $row): RuleCondition
    {
        $type = (string) $row['condition_type'];

        return RuleCondition::fromArray(
            [
                'id' => (int) $row['id'],
                'uuid' => UuidFactory::create(UuidFactory::TYPE_CONDITION, (int) $row['id']),
                'status' => Value::STATUS_PUBLISHED,
                'ruleId' => (int) $row['rule_id'],
                'ruleUuid' => UuidFactory::create(UuidFactory::TYPE_RULE, (int) $row['rule_id']),
                'type' => $this->identifierMap->getConditionType($type) ?? 'exponential_' . $type,
                'value' => $this->ruleMatcher->normalizeConditionValue($type, (string) $row['condition_value']),
            ],
        );
    }
}
