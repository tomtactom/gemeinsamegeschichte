'use strict';
// Browser-native form validation remains available without JavaScript.
// Keep errors visible and avoid duplicate or contradictory sentence validation.
document.querySelectorAll('textarea[maxlength]').forEach((field) => {
    const hint = document.createElement('p');
    hint.className = 'hint';
    hint.setAttribute('aria-hidden', 'true');
    const update = () => { hint.textContent = field.value.length + ' / ' + field.maxLength; };
    field.insertAdjacentElement('afterend', hint);
    field.addEventListener('input', update);
    update();
});
