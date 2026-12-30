# Twitch Widget

## Overview
This application manages Twitch widgets for streamers. It specifically supports the creation of "Charity Stream widgets," which include:

- **Donation Bar Widget:** Displays the progress of fundraising.
- **Alert Widget:** Shows alerts for donations and other stream interactions.

## Prerequisites
To run this application, you will need:
- PHP 8.3+
- MySQL
- Node.js (for frontend dependencies)
- Composer (for PHP dependencies)

## Installation

### Step 1: Clone the Repository
First, clone the repository to your local machine or server:
```bash
git clone [repository-url]
cd twitch-widget
```

### Step 2: Install Dependencies
Install PHP dependencies using Composer:
```bash
composer install
```

`composer install` also downloads the HelloAsso brand fonts (ITC Franklin Gothic, ABC Diatype Rounded) into `public/fonts/` (`bin/fetch-fonts.php`, also runnable with `composer fetch-fonts`). They are licensed, so they are not committed (the folder is gitignored), and the app serves them itself so that pages do not depend on helloasso.com, whose font URLs have already changed once (the mapping to their current names is in `bin/fetch-fonts.php`). If the download fails, the back-office falls back to Impact / Arial.

The back-office (`styles.scss`) and the OBS widgets (`widget.scss`) use separate stylesheets: the HelloAsso theme never changes how widgets render on stream.

Install frontend dependencies using npm:
require node >22.12

```bash
npm install
```

### Step 3: Configure Your Environment
Copy the example environment file and then edit it with your specific configurations:
```bash
cp .env.example .env
nano .env
```

In the .env file, ensure you update the following settings:

Database connection details
API keys if applicable
Any other environment-specific variables

### Step 4: Run SQL Migrations
To set up your database, execute the SQL migrations provided:
```bash
php migrations/run.php
```

### Step 5: Build dependancies if needed
```bash
npm run build
```

## Running the Application
Once you have configured your environment, start your PHP server from public folder to run the application:

```bash
php -S localhost:8000
```

Access the application through your web browser:

```bash
http://localhost:8000
```

To secure your local development server with HTTPS, you can utilize ngrok. This tool provides a straightforward way to expose your localhost to the web while automatically equipping it with a valid SSL certificate. To start using ngrok and enable HTTPS, simply run the following command in your terminal:

```bash
ngrok http 8000
```

This command will create a secure tunnel to your localhost server running on port 8000, allowing you to safely test your application's HTTPS functionality. Ensure that your application is running on port 8000 or adjust the port number in the command accordingly.
Also update WEBSITE_DOMAIN from you env file

## Tests

The project includes a PHPUnit test suite covering token management, widget rendering and dashboard display. Tests are fully isolated (SQLite in-memory, mocked dependencies) and require no running database or external API.

### Run the tests

```bash
./vendor/bin/phpunit --testdox
```

### Test structure

```
tests/
├── bootstrap.php
└── Unit/
    ├── Services/
    │   ├── ApiWrapperTest.php          # Token generation & refresh (OAuth)
    │   └── BrevoMailerTest.php         # Brevo email sending (mocked HTTP client)
    ├── Repositories/
    │   └── AccessTokenRepositoryTest.php  # Token storage & retrieval (SQLite)
    └── Controllers/
        ├── AdminControllerTest.php     # Dashboard display (admin / user roles)
        └── WidgetControllerTest.php    # Alert & donation widgets (render + JSON fetch)
```

### Coverage areas

| Suite | Tests | What is verified |
|---|---|---|
| **Token generation** | 6 | Valid token returned, generation when absent, regeneration when expired, API errors |
| **Token refresh** | 6 | Successful refresh, DB update, API errors, expired refresh token |
| **Token storage** | 10 | Insert, update, select by slug, null slug (global token), unknown org |
| **Dashboard** | 4 | Admin vs user template, flash messages forwarded, query isolation |
| **Widget Alert** | 8 | 200 render, 400/404/500 errors, JSON fetch, cache update |
| **Widget Donation** | 9 | 200 render, 400/404 errors, JSON fetch, cache update on amount change, multi-stream events |

### CI integration

Tests run automatically via GitHub Actions (`php-tests.yml`) on every push and on pull requests targeting `develop` or `main`.

Deployment is handled natively by Clever Cloud, which watches the GitHub repository:

| Branch | Clever Cloud app |
|---|---|
| `develop` | `ha-stream-sandbox` |
| `main` | `ha-stream-prod` |

Clever Cloud deploys on push without waiting for the tests: merge into `develop` or `main` through pull requests once the tests are green.

## Architecture & Code Organization

### Framework & Technologies
- **Backend:** PHP 8.3 with Slim Framework 4
- **Frontend:** Bootstrap 5.3, CountUp.js, Moment.js, Vite.js
- **Database:** MySQL
- **Template Engine:** Twig
- **Dependency Injection:** PHP-DI
- **Cloud Storage:** Azure Blob Storage
- **Email Service:** Brevo (transactional API)

### Project Structure

```
twitch-widget/
├── public/                 # Web root directory
│   ├── dist/               # Compiled CSS and Javascript files
│   └── index.php          # Application entry point
├── src/                   # Application source code
│   ├── Assets/            # Assets folders (scss + js)
│   ├── Controllers/      # Request handlers
│   ├── Logging/          # Logger factory and Datadog JSON formatter
│   ├── Models/           # Data models
│   ├── Repositories/     # Data access layer
│   ├── Services/         # Business logic services
│   ├── Middlewares/      # Request/response middleware
│   └── views/            # Twig templates
├── migrations/           # Database migration files
└── vendor/               # Composer dependencies
└── node_modules/         # NPM dependencies
```

### Key Components

#### Controllers (`src/Controllers/`)
- **HomeController:** Handles public pages (home, password reset)
- **LoginController:** Manages authentication and OAuth flow
- **AdminController:** Admin panel functionality
- **ApiController:** API endpoints for external integrations
- **WidgetController:** Widget rendering and data endpoints

#### Models (`src/Models/`)
- **User:** User account management
- **Stream:** Stream configuration and data
- **Event:** Event management
- **WidgetAlert/WidgetDonation:** Widget-specific data models
- **AccessToken/AuthorizationCode:** OAuth token management

#### Repositories (`src/Repositories/`)
- **UserRepository:** User data operations
- **StreamRepository:** Stream data operations
- **EventRepository:** Event data operations
- **WidgetRepository:** Widget data operations
- **FileManager:** File upload/management via Azure Blob Storage

#### Services (`src/Services/`)
- **ApiWrapper:** External API integrations and OAuth handling
- **Mailer / BrevoMailer:** Transactional emails (`Mailer` interface, sent through the Brevo API)

#### Middlewares (`src/Middlewares/`)
- **AuthMiddleware:** Session-based authentication (the user is read again from the database on every request)
- **AuthAdminMiddleware:** Admin role verification
- **AuthApiMiddleware:** API authentication

### Widget System
The application provides two main widget types:

1. **Alert Widget** (`/widget-stream-alert/{id}`)
   - Displays real-time donation alerts
   - Updates via AJAX polling
   - Customizable styling and animations

2. **Donation Bar Widget** (`/widget-stream-donation/{id}`)
   - Shows fundraising progress
   - Real-time goal tracking
   - Animated progress bars

3. **Card Widget** (`/widget-stream-card/{id}` / `/widget-event-card/{id}`)
   - Donation card with progress bar, amount and donor count

#### Cache & mise à jour des widgets

Les widgets se mettent à jour via un **polling AJAX toutes les 10 secondes** côté navigateur (appel aux endpoints `/fetch`).

Pour éviter de surcharger l'API HelloAsso, un **cache serveur avec TTL** est en place :

- Chaque widget stocke ses données en cache dans la colonne `cache_data` (JSON) et un horodatage `cache_updated_at` en base de données.
- Lors d'un appel `/fetch`, le serveur vérifie d'abord si le cache est encore **frais** (âge < TTL). Si oui, les données en cache sont retournées directement **sans aucun appel à l'API HelloAsso**.
- Si le cache est expiré, l'API HelloAsso est interrogée, puis le cache est mis à jour avec les nouvelles données et un nouveau timestamp.

**Le TTL est configurable** via la variable d'environnement `WIDGET_CACHE_TTL` (en secondes, défaut : **30 secondes**).

Le **montant collecté** est la somme des paiements autorisés du formulaire (endpoint `/payments`, mensualités des dons mensuels comprises, pourboires exclus), comme dans le back-office de l'association. Le cache garde le montant cumulé et le `continuation_token` des paiements (`payments_continuation_token`) : chaque rafraîchissement ne relit que les nouveaux paiements. Le **nombre de donateurs** continue d'être compté à partir des commandes (`continuation_token`). Un cache créé avant ce changement (sans `payments_continuation_token`) voit son montant recalculé depuis le début au premier rafraîchissement, ses donateurs sont conservés.

Cela garantit qu'**un seul appel API HelloAsso** est effectué par widget et par période de TTL, quel que soit le nombre de visiteurs simultanés.

### Database Migrations
Database schema is managed through SQL migration files in the `migrations/` directory:
- `00-init-db.sql`: Initial database setup
- `01-add-goal-widget-text.sql`: Widget text configuration
- `02-add-user-table.sql`: User management
- `03-update-widget-alert-box.sql`: Alert widget improvements
- `04-new-bar.sql`: Donation bar widget
- `05-manage-user-reset-pwd.sql`: Password reset functionality
- `06-manage-event.sql`: Event management
- `07-improve-user-rights.sql`: User permissions

### Frontend Assets
JavaScript and CSS files are organized in `src/Assets/js/` and `src/Assets/css/`:
- **admin.js:** Admin panel functionality
- **app.js:** App module loader
- **alert.js:** Alert widget logic
- **event.js:** Event widget logic
- **stream.js:** Stream management
- **main.scss:** Global styles

### Environment Configuration
Key environment variables include:
- Database connection (DBURL, DBPORT, DBNAME, DBUSER, DBPASSWORD)
- OAuth configuration (CLIENT_ID, CLIENT_SECRET, API_URL)
- Azure Blob Storage (BLOB_CONNECTION_STRING, BLOB_URL)
- Email service (BREVO_API_KEY, optional MAIL_FROM_EMAIL / MAIL_FROM_NAME)
- Application domain (WEBSITE_DOMAIN)
- « Se connecter avec HelloAsso » (KEYCLOAK_ENABLED, KEYCLOAK_ISSUER_URL, KEYCLOAK_CLIENT_ID, KEYCLOAK_CLIENT_SECRET), voir ci-dessous
- Widget cache TTL in seconds (WIDGET_CACHE_TTL, default: 30)
- Logs (LOGLEVEL, LOG_OUTPUT, optionnellement LOG_MAX_LINE, LOG_PLAIN et DD_SERVICE / DD_ENV / DD_VERSION), voir [Logs et Datadog](#logs-et-datadog)

### Logs et Datadog

Tous les logs passent par Monolog (`App\Logging\LoggerFactory`), avec trois canaux : `app` (web), `api` (appels HelloAsso) et `cron`.
La variable `LOG_OUTPUT` choisit la sortie :

| `LOG_OUTPUT` | Sortie | Usage |
|-|-|-|
| `file` (défaut) | fichiers `logs/<APP_ENV>/<canal>.log`, rotation sur 7 jours | développement local |
| `syslog` | un message syslog JSON par log (facility `local0`, ident `DD_SERVICE`) | Clever Cloud, où le disque est éphémère |
| `errorlog` | une ligne JSON par log via `error_log()` | ancienne sortie Clever Cloud, à éviter (voir ci-dessous) |

Clever Cloud collecte tout ce qui passe par syslog (Apache en `local7`, crond en `cron`, les déploiements en `daemon` / `user`) et le transmet au drain Datadog.
En sortie `syslog`, chaque log devient donc un événement Datadog, avec le JSON seul comme message.

En sortie `errorlog`, sous PHP-FPM, Apache regroupe tous les messages `error_log()` d'une même requête sur une seule ligne (`PHP message: {…}; PHP message: {…}`) : le pipeline n'en extrait que le premier, les suivants sont perdus.
Par exemple, quand un token est rafraîchi pendant la requête qui fait passer un stream en direct, seul « Rafraîchissement du token » arrive dans Datadog, sans « Stream en direct ».

En sorties `syslog` et `errorlog`, chaque ligne suit les attributs standards de Datadog : `date`, `status` (niveau en texte), `message`, `logger.name`, `service`, `env`, `version`, puis `error.kind` / `error.message` / `error.stack` quand une exception est passée dans le contexte (`['exception' => $e]`), et le reste dans `context`.
Les tags se déduisent de l'environnement : `service` = `DD_SERVICE` (défaut `twitch-widget`), `env` = `DD_ENV` sinon `APP_ENV`, `version` = `DD_VERSION` sinon `APP_VERSION` (le commit déployé).

Les niveaux suivent une règle simple : `error` et `critical` sont réservés aux vraies pannes, celles qui doivent alerter (exception inattendue, échec d'envoi d'email, API HelloAsso en erreur, cron planté).
Ce qui vient d'un visiteur ou d'une dépendance qui se dégrade sans casser le service reste un `warning` : URL de widget erronée (« Widget introuvable »), token expiré (401 sur `/fetch` ou au démarrage d'un live), appel API en échec mais widget rendu avec son cache.
Les erreurs HTTP du client (404, 405, 403…) ne sont pas loggées du tout (`App\Handlers\HttpErrorHandler`) : un robot qui se trompe d'URL ou de méthode n'est pas un événement.

En sortie `syslog`, la ligne arrive intacte : le formateur garde accents et guillemets, et ne la borne qu'à 8 000 octets (`LOG_MAX_LINE`).
Les deux paragraphes suivants ne concernent que la sortie `errorlog`.

Sous PHP-FPM, le runtime Clever Cloud coupe les messages d'`error_log()` vers 1 Ko (constaté : coupure à ~1 045 caractères), ce qui rendrait le JSON invalide.
Le formateur ramène donc chaque ligne à 1 000 octets (`LOG_MAX_LINE`, `0` pour désactiver ; aucune limite en CLI, donc pour le cron) en raccourcissant d'abord la pile, puis le message, puis `extra` et `context`.

Apache réécrit aussi ces messages avant que Clever Cloud ne les collecte : antislashs doublés, retours à la ligne en `\n`, octets non ASCII en `\xc3\xa9`. Un échappement JSON (`\n`, `\"`, `é`) n'y survit pas, et un simple accent suffit à rendre la ligne illisible.
Le formateur n'émet donc que de l'ASCII imprimable, sans guillemet ni antislash dans les valeurs (`LOG_PLAIN`, `1` ou `0` pour forcer ; actif par défaut hors CLI) : accents translittérés (« é » devient « e »), retours à la ligne remplacés par ` | `, guillemets par des apostrophes, antislashs par des `/`. Le cron, qui tourne en CLI, garde ses accents.

**Brancher une app Clever Cloud sur Datadog** (site EU), une fois par app :

```bash
clever env set LOG_OUTPUT syslog --alias sandbox     # ou --alias prod
clever env set DD_ENV sandbox --alias sandbox        # prod pour --alias prod

# La clé API Datadog va dans l'URL du drain : la lire depuis une variable, ne jamais la commiter
clever drain create datadog \
  "https://http-intake.logs.datadoghq.eu/v1/input/$DD_API_KEY?ddsource=clevercloud&service=twitch-widget&ddtags=env:sandbox" \
  --alias sandbox
```

Vérifier ensuite avec `clever logs --alias sandbox` : chaque log y apparaît sur sa propre ligne `{"date":…}`. En sortie `errorlog`, on voit à la place `… AH01071: Got error 'PHP message: {"date":…}'` (web, enveloppe d'Apache) ou `(bas) CMDOUT ({"date":…})` (cron, enveloppe de crond) ; les erreurs PHP natives (fatales, warnings) passent toujours par Apache. Puis, dans Datadog, chercher `service:twitch-widget env:sandbox`.

**Côté Datadog, une seule fois pour toute l'org.** Les index de l'org sont tous filtrés par service : un log qui ne correspond à aucun index est ingéré puis jeté (on ne le voit que dans la métrique `datadog.estimated_usage.logs.ingested_events`, avec `datadog_index:N/A`). Il faut donc :

1. un **index** `twitch-widget` : filtre `service:twitch-widget`, 7 jours de rétention, 10 000 événements par jour (créé) ;
2. un **pipeline** `Log HA Stream`, qui demande la permission `logs_write_pipelines`. La définition complète est dans [docs/datadog/pipeline-twitch-widget.json](docs/datadog/pipeline-twitch-widget.json) : à importer par l'API (`POST /api/v1/logs/config/pipelines` sur `api.datadoghq.eu`) ou à recréer à la main (Logs → Configuration → Pipelines). Il contient un parseur Grok, puis des remappers `date`, `status` et `message`. Les règles Grok qui extraient le JSON (enveloppe Apache, enveloppe crond, puis message syslog brut) :

```text
php_web \[%{data:apache.timestamp}\] \[proxy_fcgi:error\] %{data:apache.context} AH01071: Got error 'PHP message: %{data::json}'%{data:apache.suffix}
php_cron \(%{notSpace:cron.user}\) CMDOUT \(%{data::json}\)
php_syslog %{data::json}
```

Tant que le pipeline n'existe pas, les logs sont visibles mais en texte brut, et **tous les logs web ressortent en `status:error`** : Clever Cloud classe en `err` tout ce qui passe par `error_log()`. Ne pas créer de monitor sur le statut avant. Une fois le pipeline en place, `@logger.name`, `@error.kind`, `@context.*` et le vrai `status` sont exploitables.

Apache ajoute un suffixe `, referer <url>` quand la requête a un en-tête Referer, d'où le `%{data:apache.suffix}` final. Les lignes de cron qui ne sont pas du JSON (par exemple `0 token(s) à rafraîchir`) ne sont pas parsées et restent en texte brut.

Le drain ne transmet que les logs applicatifs (`--kind LOG`, la valeur par défaut). Les logs d'accès (`--kind ACCESSLOG`) ne sont pas envoyés : les routes `/fetch` des widgets sont appelées en boucle par OBS et noieraient le reste.
Pour la même raison, un 401 sur ces routes (token expiré, déjà signalé dans l'admin) est loggé en `warning` et non en `error`.

Les traces APM ne sont pas en place : `dd-trace-php` a besoin d'un agent Datadog joignable depuis Clever Cloud. Une fois l'APM activé avec `DD_LOGS_INJECTION=true`, `trace_id` et `span_id` sont ajoutés aux logs sans modifier ce code.

### Connexion avec HelloAsso (Keycloak)

Le formulaire email / mot de passe cohabite avec un bouton « Se connecter avec HelloAsso » (OpenID Connect, code d'autorisation + PKCE, realm `helloasso`). Il est **désactivé par défaut** (`KEYCLOAK_ENABLED=false`).

- **Rôle de Keycloak** : identifier l'utilisateur. On lit l'ID token une fois (`sub`, `email`), puis la session PHP locale prend le relais : aucun token n'est conservé, « Déconnexion » ne ferme que la session locale. Les droits (`user_right`) et le rôle restent 100 % locaux.
- **Première connexion** : si un compte local porte le même email, il est rattaché automatiquement (colonne `users.keycloak_sub`) ; sinon un compte sans aucun droit est créé. Ensuite l'utilisateur est identifié par `sub`, jamais par email. Si le compte local n'avait pas vérifié son email, son mot de passe est remplacé par un mot de passe aléatoire (voir `UserRepository::linkKeycloakAccount`).
- **Refus** : plusieurs comptes locaux pour le même email, ou compte local déjà lié à un autre `sub` : la connexion est refusée et journalisée, à traiter à la main.
- **L'email local n'est pas synchronisé** avec celui de HelloAsso : un écart est seulement journalisé (`user_id`, sans l'email).
- **Configuration** : client Keycloak `stream` déclaré dans le repo `keycloak` (`stream-client.tf`), URL de retour `WEBSITE_DOMAIN/auth/keycloak/callback`. Le secret du client est généré par Keycloak (console admin : Clients > stream > Credentials) et se met dans les variables d'environnement Clever Cloud.
- **Dev local** : `localhost:3000` n'est autorisé que sur le client sandbox (jamais prod), avec `KEYCLOAK_ISSUER_URL=https://connect.helloasso-sandbox.com/realms/helloasso`.
- **Plus d'inscription sur Stream** : les routes `/register` et `POST /register` n'existent plus. Un compte naît d'une connexion HelloAsso, d'une invitation par email (`user_right`) ou de `POST /api/stream`. Le formulaire email / mot de passe reste pour les comptes existants, replié sous le bouton « Se connecter avec HelloAsso » quand Keycloak est activé. Sans Keycloak (`KEYCLOAK_ENABLED=false`), plus aucun moyen de créer un compte en libre-service : en local, utiliser la sandbox (voir ci-dessus).
