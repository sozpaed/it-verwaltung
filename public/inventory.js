'use strict';

const category = document.getElementById('device-category');
const type = document.getElementById('device-type');
if (category && type) {
    const updateType = () => {
        type.value = category.selectedOptions[0]?.dataset.typeId || '';
    };
    category.addEventListener('change', updateType);
    updateType();
}

const number = document.getElementById('inventory-number');
const modes = document.querySelectorAll('input[name="number_mode"]');
if (number && modes.length) {
    const updateNumber = () => {
        const automatic = document.querySelector('input[name="number_mode"]:checked')?.value === 'automatic';
        number.disabled = automatic;
        number.required = !automatic;
    };
    modes.forEach(mode => mode.addEventListener('change', updateNumber));
    updateNumber();
}

const area = document.getElementById('device-area');
const room = document.getElementById('device-room');
const locationChoices = document.querySelectorAll('input[name="location_kind"]');
if (area && room && locationChoices.length) {
    const updateLocationChoice = () => {
        const selected = document.querySelector('input[name="location_kind"]:checked')?.value;
        area.disabled = selected !== 'area';
        area.required = selected === 'area';
        room.disabled = selected !== 'room';
        room.required = selected === 'room';
    };
    locationChoices.forEach(choice => choice.addEventListener('change', () => {
        if (choice.checked) {
            if (choice.value === 'area') room.value = '';
            if (choice.value === 'room') area.value = '';
        }
        updateLocationChoice();
    }));
    updateLocationChoice();
}

document.querySelectorAll('.delete-setting').forEach(form => {
    const dialog = form.querySelector('dialog');
    form.querySelector('.open-delete-dialog').addEventListener('click', () => dialog.showModal());
    form.querySelector('.close-delete-dialog').addEventListener('click', () => dialog.close());
});
