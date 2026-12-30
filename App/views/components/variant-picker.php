<?php

$variantPicker = $variantPicker ?? [];
$variantPickerOptions = $variantPicker['options'] ?? [];
$variantPickerInstanceId = (string) ($variantPickerInstanceId ?? uniqid('variant-picker-', false));
$variantPickerPayload = [
    'options' => $variantPickerOptions,
    'variants' => $variantPicker['variants'] ?? [],
];
?>

<div class="variant-picker">
    <script type="application/json" data-variant-payload><?= json_encode($variantPickerPayload, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR) ?></script>
    <div class="variant-picker__options">
        <?php foreach ($variantPickerOptions as $index => $option): ?>
            <?php $variantPickerOptionId = $variantPickerInstanceId . '-' . (int) ($product['id'] ?? 0) . '-' . (int) $option['id']; ?>
            <fieldset class="variant-picker__field">
                <legend><?= htmlspecialchars((string) $option['name'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></legend>
                <label class="visually-hidden" for="<?= htmlspecialchars($variantPickerOptionId, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>">
                    <span id="<?= htmlspecialchars($variantPickerOptionId, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>-label" data-select-label><?= htmlspecialchars((string) $option['name'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></span>
                </label>
                <select id="<?= htmlspecialchars($variantPickerOptionId, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>" data-variant-option data-option-id="<?= (int) $option['id'] ?>" aria-label="<?= htmlspecialchars((string) $option['name'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>">
                    <option value="">Choisir <?= htmlspecialchars((string) $option['name'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></option>
                    <?php foreach ($option['values'] as $value): ?>
                        <option value="<?= (int) $value['id'] ?>"><?= htmlspecialchars((string) $value['label'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></option>
                    <?php endforeach; ?>
                </select>
            </fieldset>
        <?php endforeach; ?>
    </div>
    <p class="variant-picker__sku" data-variant-sku hidden></p>
</div>

<?php unset($variantPicker, $variantPickerOptions, $variantPickerPayload, $variantPickerInstanceId, $variantPickerOptionId, $index, $option, $value); ?>
