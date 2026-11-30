import '../scss/styles.scss';
import * as bootstrap from 'bootstrap'

// Les scripts inline des vues (création de stream, toasts…) utilisent l'objet global `bootstrap`
window.bootstrap = bootstrap;

// ── Thème clair / sombre ──
// Le script inline de layout.html.twig applique le thème avant le rendu ; ici on gère le choix
// « Thème » du pied de page et le suivi de l'appareil. « auto » (aucune valeur enregistrée) suit prefers-color-scheme.
const THEME_KEY = 'ha-theme';
const darkQuery = window.matchMedia('(prefers-color-scheme: dark)');

function storedTheme() {
    try {
        const value = localStorage.getItem(THEME_KEY);
        return value === 'light' || value === 'dark' ? value : 'auto';
    } catch (e) {
        return 'auto';
    }
}

function applyTheme(preference) {
    const theme = preference === 'auto' ? (darkQuery.matches ? 'dark' : 'light') : preference;
    document.documentElement.setAttribute('data-bs-theme', theme);
    document.querySelectorAll('[data-theme-value]').forEach(item => {
        const active = item.dataset.themeValue === preference;
        item.setAttribute('aria-pressed', String(active));
    });
}

document.querySelectorAll('[data-theme-value]').forEach(item => {
    item.addEventListener('click', () => {
        const preference = item.dataset.themeValue;
        try {
            if (preference === 'auto') {
                localStorage.removeItem(THEME_KEY);
            } else {
                localStorage.setItem(THEME_KEY, preference);
            }
        } catch (e) {
            // Stockage indisponible (navigation privée…) : le choix vaut pour la page en cours
        }
        applyTheme(preference);
    });
});

// Back-office uniquement : les widgets (widget.html.twig) chargent aussi ce fichier, mais doivent
// rester transparents. Un data-bs-theme="dark" y passerait la page en color-scheme: dark, et le
// navigateur peint alors un fond opaque (noir) derrière l'iframe sur le site qui l'intègre.
if (document.body.classList.contains('ha-app')) {
    darkQuery.addEventListener('change', () => {
        if (storedTheme() === 'auto') {
            applyTheme('auto');
        }
    });

    applyTheme(storedTheme());
}


const tooltipTriggerList = document.querySelectorAll('[data-bs-toggle="tooltip"]');
const tooltipList = [...tooltipTriggerList].map(tooltipTriggerEl => new bootstrap.Tooltip(tooltipTriggerEl))


const toastLiveExample = document.getElementById('liveToast')
if (toastLiveExample) {
    const toastBootstrap = bootstrap.Toast.getOrCreateInstance(toastLiveExample)
    toastBootstrap.show()
}

function confirmDelete(event) {
    if (!confirm("Êtes-vous sûr de vouloir supprimer cet élément ? Cette action est irréversible.")) {
        event.preventDefault();
    }
}
