(() => {
    if (!document.querySelector('link[rel="manifest"]')) {
        const manifeste = document.createElement('link');
        manifeste.rel = 'manifest';
        manifeste.href = 'manifest.webmanifest';
        document.head.appendChild(manifeste);
    }

    const zone = document.getElementById('zoneNotifications');
    const modele = document.getElementById('modeleNotification');
    const modal = document.getElementById('confirmationApplication');
    const titreModal = document.getElementById('titreConfirmationApplication');
    const messageModal = document.getElementById('messageConfirmationApplication');
    const boutonAnnuler = document.getElementById('annulerConfirmationApplication');
    const boutonConfirmer = document.getElementById('validerConfirmationApplication');
    let actionEnAttente = null;
    let elementActif = null;
    let formulaireAutorise = null;

    window.notifier = (message, type = 'info') => {
        const notification = modele.content.firstElementChild.cloneNode(true);
        const types = ['success', 'warning', 'error', 'info'];
        const typeValide = types.includes(type) ? type : 'info';
        notification.dataset.type = typeValide;
        notification.setAttribute('role', typeValide === 'error' ? 'alert' : 'status');
        notification.querySelector('.app-notification-message').textContent = message;
        notification.querySelector('.app-notification-close').addEventListener('click', () => notification.remove());
        zone.appendChild(notification);
        window.setTimeout(() => notification.remove(), 5000);
    };

    const fermerConfirmation = () => {
        modal.classList.add('hidden');
        modal.classList.remove('flex');
        actionEnAttente = null;
        if (elementActif && elementActif.isConnected) elementActif.focus();
    };

    const ouvrirConfirmation = (message, action, options = {}) => {
        elementActif = document.activeElement;
        actionEnAttente = action;
        titreModal.textContent = options.title || 'Confirmer cette action';
        messageModal.textContent = message;
        boutonConfirmer.textContent = options.confirmLabel || 'Confirmer';
        boutonConfirmer.dataset.variant = options.variant === 'danger' ? 'danger' : 'default';
        modal.classList.remove('hidden');
        modal.classList.add('flex');
        boutonAnnuler.focus();
    };

    window.confirmer = (message, action, options = {}) => {
        ouvrirConfirmation(message, action, options);
    };

    const panneauPush = document.getElementById('pushControls');
    if (panneauPush) {
        const statutPush = document.getElementById('pushStatus');
        const boutonPush = document.getElementById('pushToggle');
        const boutonTestPush = document.getElementById('pushTest');
        let configurationPush = null;
        let inscriptionServiceWorker = null;
        let abonnementPush = null;
        let envoiEnCours = false;
        boutonPush.disabled = true;

        const afficherEtatPush = (message, actif = false) => {
            statutPush.textContent = message;
            boutonPush.textContent = actif ? 'Désactiver' : 'Activer';
            boutonTestPush.classList.toggle('hidden', !actif);
        };

        const cleApplicationVersOctets = cle => {
            const padding = '='.repeat((4 - cle.length % 4) % 4);
            const base64 = (cle + padding).replace(/-/g, '+').replace(/_/g, '/');
            return Uint8Array.from(window.atob(base64), caractere => caractere.charCodeAt(0));
        };

        const envoyerActionPush = async donnees => {
            const reponse = await fetch('push_subscriptions.php', {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-Token': configurationPush.csrfToken
                },
                body: JSON.stringify(donnees)
            });
            const resultat = await reponse.json();
            if (!reponse.ok) throw new Error(resultat.error || 'Impossible de gérer les notifications.');
            return resultat;
        };

        const initialiserPush = async () => {
            if (!('serviceWorker' in navigator) || !('PushManager' in window) || !('Notification' in window)) {
                afficherEtatPush('Les notifications système ne sont pas prises en charge par ce navigateur.');
                boutonPush.disabled = true;
                return;
            }

            try {
                const reponse = await fetch('push_subscriptions.php?action=config', {
                    credentials: 'same-origin',
                    cache: 'no-store'
                });
                const resultat = await reponse.json();
                if (!reponse.ok) throw new Error(resultat.error || 'Impossible de lire la configuration des notifications.');
                configurationPush = resultat;

                if (!configurationPush.enabled) {
                    afficherEtatPush('Les notifications doivent être configurées sur le serveur.');
                    boutonPush.disabled = true;
                    return;
                }

                inscriptionServiceWorker = await navigator.serviceWorker.register('service-worker.js');
                abonnementPush = await inscriptionServiceWorker.pushManager.getSubscription();
                if (Notification.permission === 'denied') {
                    afficherEtatPush('Autorisation bloquée dans les réglages du navigateur.');
                    boutonPush.disabled = true;
                    return;
                }

                boutonPush.disabled = false;
                if (abonnementPush) {
                    await envoyerActionPush({ action: 'subscribe', subscription: abonnementPush.toJSON() });
                    afficherEtatPush('Notifications système activées sur cet appareil.', true);
                } else {
                    afficherEtatPush('Recevez les alertes importantes même lorsque l’application est fermée.');
                }
            } catch (erreur) {
                afficherEtatPush(erreur.message);
                boutonPush.disabled = true;
            }
        };

        boutonPush.addEventListener('click', async () => {
            if (envoiEnCours || !configurationPush || !inscriptionServiceWorker) return;
            if (abonnementPush) {
                window.confirmer('Désactiver les notifications système sur cet appareil ?', async () => {
                    if (envoiEnCours) return;
                    envoiEnCours = true;
                    boutonPush.disabled = true;
                    try {
                        await envoyerActionPush({ action: 'unsubscribe', endpoint: abonnementPush.endpoint });
                        await abonnementPush.unsubscribe();
                        abonnementPush = null;
                        afficherEtatPush('Notifications système désactivées sur cet appareil.');
                        window.notifier('Notifications désactivées.', 'success');
                    } catch (erreur) {
                        window.notifier(erreur.message, 'error');
                    } finally {
                        boutonPush.disabled = false;
                        envoiEnCours = false;
                    }
                }, { title: 'Désactiver les notifications', confirmLabel: 'Désactiver' });
                return;
            }

            envoiEnCours = true;
            boutonPush.disabled = true;
            try {
                let permission = Notification.permission;
                if (permission === 'default') permission = await Notification.requestPermission();
                if (permission !== 'granted') {
                    afficherEtatPush('Autorisez les notifications dans les réglages du navigateur.');
                    window.notifier('L’autorisation des notifications n’a pas été accordée.', 'warning');
                    return;
                }

                abonnementPush = await inscriptionServiceWorker.pushManager.subscribe({
                    userVisibleOnly: true,
                    applicationServerKey: cleApplicationVersOctets(configurationPush.publicKey)
                });
                const resultat = await envoyerActionPush({
                    action: 'subscribe',
                    subscription: abonnementPush.toJSON()
                });
                afficherEtatPush('Notifications système activées sur cet appareil.', true);
                window.notifier(resultat.message, 'success');
            } catch (erreur) {
                afficherEtatPush(erreur.message);
                window.notifier(erreur.message, 'error');
            } finally {
                boutonPush.disabled = false;
                envoiEnCours = false;
            }
        });

        boutonTestPush.addEventListener('click', async () => {
            if (envoiEnCours) return;
            envoiEnCours = true;
            boutonTestPush.disabled = true;
            try {
                const resultat = await envoyerActionPush({ action: 'test' });
                window.notifier(resultat.message, 'success');
            } catch (erreur) {
                window.notifier(erreur.message, 'error');
            } finally {
                boutonTestPush.disabled = false;
                envoiEnCours = false;
            }
        });

        initialiserPush();
    }

    boutonAnnuler.addEventListener('click', fermerConfirmation);
    boutonConfirmer.addEventListener('click', () => {
        const action = actionEnAttente;
        fermerConfirmation();
        if (action) action();
    });

    modal.addEventListener('click', event => {
        if (event.target === modal) fermerConfirmation();
    });

    document.addEventListener('keydown', event => {
        if (modal.classList.contains('hidden')) return;
        if (event.key === 'Escape') {
            fermerConfirmation();
            return;
        }

        if (event.key === 'Tab') {
            const elements = modal.querySelectorAll('button:not([disabled]), [href], input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])');
            const premier = elements[0];
            const dernier = elements[elements.length - 1];
            if (event.shiftKey && document.activeElement === premier) {
                event.preventDefault();
                dernier.focus();
            } else if (!event.shiftKey && document.activeElement === dernier) {
                event.preventDefault();
                premier.focus();
            }
        }
    });

    document.addEventListener('submit', event => {
        const form = event.target.closest('form[data-confirm]');
        if (!form) return;
        if (form === formulaireAutorise) {
            formulaireAutorise = null;
            return;
        }

        event.preventDefault();
        ouvrirConfirmation(form.dataset.confirm, () => {
            formulaireAutorise = form;
            if (typeof form.requestSubmit === 'function') {
                form.requestSubmit();
                if (formulaireAutorise === form) formulaireAutorise = null;
            } else {
                form.submit();
            }
        }, {
            title: form.dataset.confirmTitle,
            confirmLabel: form.dataset.confirmLabel,
            variant: form.dataset.confirmVariant
        });
    });
})();
