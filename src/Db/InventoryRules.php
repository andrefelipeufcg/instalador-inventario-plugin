<?php

namespace GlpiPlugin\Instaladorinventarioplugin\Db;

/**
 * Regras do próprio GLPI geradas a partir do bloco: "Etiqueta de inventário = etiqueta do bloco"
 * atribui a entidade e a localização. O GLPI continua sendo quem aplica as regras.
 */
final class InventoryRules
{
    /** Classe da regra => campo atribuído. */
    private const RULES = [\RuleImportEntity::class => 'entities_id', \RuleLocation::class => 'locations_id'];

    /**
     * Recria as regras do bloco; um valor nulo (ou ausente) só remove a regra.
     *
     * @param array{entities_id?:?int, locations_id?:?int} $values
     */
    public static function sync(int $blockId, string $tag, array $values): bool
    {
        foreach (self::RULES as $class => $field) {
            $rule = new $class();
            $uuid = 'instaladorinventarioplugin-' . $field . '-' . $blockId;
            $rule->deleteByCriteria(['uuid' => $uuid], true);
            $value = $values[$field] ?? null;
            if ($value === null) {
                continue;
            }
            $id = $rule->add([
                'sub_type' => $class,
                'uuid' => $uuid,
                'name' => 'Instalador do inventário: ' . $tag,
                'comment' => 'Mantida pelo plugin Instalador do inventário; é recriada ao salvar o bloco.',
                'match' => \Rule::AND_MATCHING,
                // Nasce desativada: sem o critério, a regra valeria para qualquer inventário.
                'is_active' => 0,
                'entities_id' => 0,
                'is_recursive' => 1,
                // A etiqueta é exata: a regra do bloco vem antes das regras gerais (por IP, por exemplo).
                'ranking' => 0,
            ]);
            if (!$id) {
                return false;
            }
            if (!(new \RuleCriteria())->add(['rules_id' => $id, 'criteria' => 'tag', 'condition' => \Rule::PATTERN_IS, 'pattern' => $tag])
                || !(new \RuleAction())->add(['rules_id' => $id, 'action_type' => 'assign', 'field' => $field, 'value' => $value])
                || !$rule->update(['id' => $id, 'is_active' => 1])) {
                $rule->delete(['id' => $id], true);

                return false;
            }
        }

        return true;
    }
}
