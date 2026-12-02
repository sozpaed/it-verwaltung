(() => {
    const target = document.querySelector('[data-totp-qr]');
    if (!target) {
        return;
    }

    const inputId = target.dataset.usernameInput;
    const usernameInput = inputId ? document.getElementById(inputId) : null;
    const issuer = 'IT-Verwaltung';

    function render() {
        const username = usernameInput ? usernameInput.value.trim() : target.dataset.username;
        if (!username || !/^[a-zA-Z0-9._-]{1,100}$/.test(username)) {
            target.textContent = 'Gib einen gültigen Benutzernamen ein, um den QR-Code anzuzeigen.';
            return;
        }
        try {
            if (typeof qrcode !== 'function' || !/^[A-Z2-7]{32}$/.test(target.dataset.totpSecret || '')) {
                throw new Error('QR-Erzeugung nicht verfügbar.');
            }
            const label = `${encodeURIComponent(issuer)}:${encodeURIComponent(username)}`;
            const parameters = new URLSearchParams({
                secret: target.dataset.totpSecret,
                issuer,
                algorithm: 'SHA1',
                digits: '6',
                period: '30',
            });
            const qr = qrcode(0, 'M');
            qr.addData(`otpauth://totp/${label}?${parameters.toString()}`);
            qr.make();
            target.innerHTML = qr.createSvgTag({
                cellSize: 4,
                margin: 16,
                scalable: true,
                title: 'QR-Code für die Zwei-Faktor-Einrichtung',
            });
        } catch (error) {
            target.textContent = 'Der QR-Code konnte nicht erstellt werden. Bitte den Einrichtungsschlüssel manuell eingeben.';
        }
    }

    if (inputId && !usernameInput) {
        target.textContent = 'Der QR-Code konnte nicht erstellt werden. Bitte den Einrichtungsschlüssel manuell eingeben.';
        return;
    }
    if (usernameInput) {
        usernameInput.addEventListener('input', render);
    }
    render();
})();
