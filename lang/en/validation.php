<?php

/*
 * Only the names of list fields are set here; every message itself comes from
 * Laravel's own validation file. Without these, an error on the second variant
 * reads "The variants.1.sku field ..." - an internal path nobody on the screen
 * can match to a box. With them it reads "The variant SKU field ...".
 */
return [
    'attributes' => [
        'variants.*.name' => 'variant name',
        'variants.*.price' => 'variant price',
        'variants.*.sku' => 'variant SKU',
        'variants.*.is_default' => 'default variant',
        'variants.*.is_active' => 'variant status',
        'variants.*.sort_order' => 'variant order',

        'modifiers.*.name' => 'option name',
        'modifiers.*.price_delta' => 'option price',
        'modifiers.*.is_default' => 'default option',
        'modifiers.*.is_active' => 'option status',
        'modifiers.*.sort_order' => 'option order',

        'modifier_groups.*.modifier_group_id' => 'modifier group',
        'modifier_groups.*.min_selections' => 'minimum picks',
        'modifier_groups.*.max_selections' => 'maximum picks',
        'modifier_groups.*.is_required' => 'required',
        'modifier_groups.*.sort_order' => 'modifier group order',

        'slots.*.name' => 'slot name',
        'slots.*.quantity' => 'slot quantity',
        'slots.*.options' => 'slot items',
        'slots.*.min_choices' => 'minimum picks',
        'slots.*.max_choices' => 'maximum picks',
        'choices.*.combo_slot_id' => 'combo slot',
        'choices.*.menu_item_variant_id' => 'combo item',
        'slots.*.options.*.menu_item_variant_id' => 'slot option item',
        'slots.*.options.*.price_delta' => 'option upgrade price',

        'conditions.*.type' => 'condition type',
        'conditions.*.payload' => 'condition settings',
        'groups.*.label' => 'group name',
        'groups.*.order_item_ids' => 'group items',

        'items.*.variant_id' => 'item',
        'items.*.sku' => 'item SKU',
        'items.*.line_discount' => 'line discount',
        'items.*.halves' => 'pizza halves',
        'items.*.modifiers' => 'add-ons',
        'items.*.modifiers.*.modifier_id' => 'add-on',
        'items.*.modifiers.*.quantity' => 'add-on quantity',
        'items.*.combo_id' => 'combo',
        'items.*.combo_line_key' => 'combo line',
        'variants.*.id' => 'variant',
        'modifiers.*.id' => 'option',
        'modifier_groups.*.is_enabled' => 'add-on group status',
        'lines.*.id' => 'line',
        'lines.*.counted_base' => 'counted quantity',
        'lines.*.note' => 'line note',
        'menu_item_ids.*' => 'menu item',

        'lines.*.inventory_item_id' => 'item',
        'lines.*.quantity' => 'quantity',
        'lines.*.unit_id' => 'unit',
        'lines.*.unit_price' => 'unit price',
        'lines.*.selling_price' => 'selling price',
        'lines.*.tax_rate' => 'tax rate',
        'lines.*.waste_pct' => 'waste %',
        'lines.*.expiry_date' => 'expiry date',
        'lines.*.reason' => 'reason',
        'lines.*.reason_code' => 'reason',
        'lines.*.purchase_order_line_id' => 'order line',

        'items.*.quantity' => 'quantity',
        'items.*.notes' => 'note',
        'payments.*.payment_method_id' => 'payment method',
        'payments.*.amount' => 'amount',
        'payments.*.tendered' => 'amount tendered',
        'payments.*.change' => 'change',
        'payments.*.reference' => 'payment reference',

        'rows.*.account_code' => 'account',
        'rows.*.debit' => 'debit',
        'rows.*.credit' => 'credit',
        'rows.*.description' => 'line description',

        'tables.*.id' => 'table',
        'tables.*.x' => 'table position',
        'tables.*.y' => 'table position',
        'commission_rules.*.valid_from' => 'start date',
        'employee_ids.*' => 'employee',
        'branch_ids.*' => 'branch',
        'roles.*' => 'role',
        'permissions.*' => 'permission',
        'modules.*' => 'module',
        'types.*' => 'type',
        'advance_opt_outs.*' => 'employee',
    ],
];
