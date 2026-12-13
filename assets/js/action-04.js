(() => {
    const productSelect = document.querySelector('[data-reward-product]');
    const variantSelect = document.querySelector('[data-reward-variant]');
    const typeSelect = document.querySelector('[data-reward-type]');
    const form = document.querySelector('[data-reward-form]');
    if (!productSelect || !variantSelect || !typeSelect || !form) return;

    const syncVariants = () => {
        const productId = productSelect.value;
        variantSelect.value = '';
        [...variantSelect.options].forEach((option) => {
            option.hidden = option.value !== '' && option.dataset.product !== productId;
        });
    };

    const syncRewardType = () => {
        const isCustom = typeSelect.value === 'custom';
        document.querySelectorAll('[data-menu-reward-fields]').forEach((field) => {
            field.hidden = isCustom;
        });
        document.querySelectorAll('[data-custom-reward-fields]').forEach((field) => {
            field.hidden = !isCustom;
        });
        productSelect.required = !isCustom;
        form.elements.stock_quantity.required = isCustom;
        if (isCustom) {
            productSelect.value = '';
            variantSelect.value = '';
        }
    };

    productSelect.addEventListener('change', syncVariants);
    typeSelect.addEventListener('change', syncRewardType);
    document.querySelectorAll('[data-edit-reward]').forEach((button) => {
        button.addEventListener('click', () => {
            const reward = JSON.parse(button.dataset.editReward);
            form.elements.reward_id.value = String(reward.id);
            form.elements.name.value = reward.name;
            form.elements.reward_type.value = reward.reward_type || 'menu';
            form.elements.product_id.value = reward.product_id ? String(reward.product_id) : '';
            syncVariants();
            form.elements.variant_id.value = reward.variant_id ? String(reward.variant_id) : '';
            form.elements.points_required.value = String(reward.points_required);
            form.elements.stock_quantity.value = reward.stock_quantity ? String(reward.stock_quantity) : '';
            form.elements.minimum_tier.value = reward.minimum_tier;
            form.elements.is_active.value = String(reward.is_active);
            syncRewardType();
            form.scrollIntoView({ behavior: 'smooth', block: 'start' });
        });
    });
    syncVariants();
    syncRewardType();
})();
