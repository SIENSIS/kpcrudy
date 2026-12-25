# kpcrudy · demo application

**English** · [Català](README_CA.md)

An event management application built to show every feature of the [kpcrudy](../README_EN.md) library. Each management screen is an automatic CRUD configured in a single controller method.

The demo is in English (data, texts and command messages), so it can be integrated into any project.

Every page has a **Code for this page** button in the top bar. It opens a panel with the code of the controller that generates the page and the list of features it demonstrates.

The demo is a **module of the library** ([src/Demo](../src/Demo)) and is installed with a `spark` command, both in your own project and in the project in this folder.

---

## Installing it in your project

Requirements: a CodeIgniter 4 project with kpcrudy installed, the database configured and, for the sample images, the `gd` extension.

```bash
php spark kpcrudy:demo install
```

Open `http://your-project/kpcrudy-demo`.

The command **does not copy or modify any file of the project**:

| What it creates | Where |
|---|---|
| 5 tables with sample data | `kpdemo_categories`, `kpdemo_users`, `kpdemo_user_interests`, `kpdemo_events`, `kpdemo_attendances` |
| Avatars and posters | `public/uploads/kpcrudy-demo/` |
| Marker file (with the key for the demo's masked ids) | `writable/kpcrudy-demo.json` |

The routes (`/kpcrudy-demo/...`) are registered by the library itself: CodeIgniter discovers the module's [src/Config/Routes.php](../src/Config/Routes.php) file, which only enables them if the marker file exists and it is not production (see the notes). The `kpdemo_` and `kpcrudy-demo` prefixes avoid any collision with the project's tables, URLs, files and session (for example, with its own `users` table or Shield's).

### Other actions

```bash
php spark kpcrudy:demo status       # what is installed and how many records each table has
php spark kpcrudy:demo reset        # restores the initial data (also from the "Reset data" button on the home page, outside production)
                                    # also needed after updating kpcrudy if the demo tables changed
php spark kpcrudy:demo uninstall    # deletes tables, images and marker: the project is left as it was
```

| Option | Description |
|---|---|
| `--yes` | Does not ask for confirmation (`uninstall`, `reset`) |
| `--force` | `install`: if tables from a previous installation are left over, deletes them and starts again |
| `--allow-production` | `install`, `reset`: run even if `ENVIRONMENT` is `production`; with `install`, the demo routes are also registered there |

`uninstall` also works if an installation was left half-finished.

### Other commands with the demo

The demo CRUDs use their own configuration ([CrudConfig](../src/Demo/Config/CrudConfig.php)), with a masking and signing key that is not the project's. That is why the commands that work with masked codes and signed URLs must **always** be run there with `--config "Kpcrudy\Demo\Config\CrudConfig"`; without it, the codes do not match, the signatures show as invalid and, if the project has no key, `writable/kpcrudy/mask.key` is created. URLs containing `&` must be quoted.

```bash
# Masked code of events 1 and 2, and the other way round
php spark kpcrudy:maskid kpdemo_events 1 2 --config "Kpcrudy\Demo\Config\CrudConfig"
php spark kpcrudy:unmaskid kpdemo_events <code> --config "Kpcrudy\Demo\Config\CrudConfig"

# Link to the shared agenda valid for 7 days, and check it
php spark kpcrudy:signurl kpcrudy-demo/shared/agenda --ttl 604800 --free-query --config "Kpcrudy\Demo\Config\CrudConfig"
php spark kpcrudy:checkurl "<url>" --config "Kpcrudy\Demo\Config\CrudConfig"

# See what kpcrudy:make would generate for a demo table, without writing anything
php spark kpcrudy:make kpdemo_categories --dry-run
```

The real outputs of all these commands are in the [command reference](../docs/commands_EN.md).

**Notes:**

- The demo uses the `default` database connection.
- The demo migrations are not recorded in the project's migration history: the installer runs them, so that the project's `php spark migrate:rollback` never touches them.
- If the project has route discovery disabled (`Config\Modules::$aliases` without `routes`), the command tells you the line you have to add to `app/Config/Routes.php`. The line registers nothing if the demo is not installed, but remove it when you uninstall it.
- In production (`CI_ENVIRONMENT = production`), `install` and `reset` refuse to run and the demo routes are not registered, unless it was installed with `--allow-production`. The reset from the web never exists in production.
- Do not upload `writable/kpcrudy-demo.json` to the repository or to production: it is what enables the demo routes.
- The demo is shown in English even if the project uses another language, including the library's texts.

---

## Running the project in this folder

This folder is an empty CodeIgniter 4 project set up to run the demo while the library is being developed. It loads kpcrudy directly from `../src`, registering the namespace in [app/Config/Autoload.php](app/Config/Autoload.php):

```php
public $psr4 = [
    APP_NAMESPACE => APPPATH,
    'Kpcrudy'     => ROOTPATH . '../src',
];
```

This way, any change to the library is visible immediately. A Composer `path` repository is not used because Composer cannot link a package inside a subfolder of itself.

```bash
cd demo
composer install

# Database (with XAMPP: user root, no password; configuration in .env)
mysql -u root -e "CREATE DATABASE demo_kpcrudy CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"

php spark kpcrudy:demo install
php spark serve
```

Open <http://localhost:8080>: the root redirects to `/kpcrudy-demo`. If you use another port or URL, change `app.baseURL` in the [.env](.env) file.

---

## Logging in to the demo

To make testing easier, the login page **does not ask for a password**: it shows the list of users and you just click one to log in with their profile.

- **Administrators** (`admin`, `john.smith`): access to all pages.
- **Editor** (`eddie`): the events and categories pages with fewer permissions, decided by a central permission resolver ([Libraries/DemoPermissions.php](../src/Demo/Libraries/DemoPermissions.php)), plus the user pages.
- **Users** (for example `alice`): agenda, their own registrations and profile.

Deactivated or trashed users are not shown in the list and cannot log in. There are two of each in the sample data.

The passwords still exist in the database (`admin1234` for the administrator and `user1234` for everyone else) so that the password field of the user and profile CRUDs makes sense, but the login does not use them.

---

## Data model

```
kpdemo_categories ──< kpdemo_events ──< kpdemo_attendances >── kpdemo_users ──< kpdemo_user_interests >── kpdemo_categories
```

| Table | Contents | What it demonstrates |
|---|---|---|
| `kpdemo_users` | Username, password, first name, last name, email, photo, date of birth, bio, role, active | Trash, images, passwords, enum, boolean, unique rules |
| `kpdemo_categories` | Internal name and color | Model mode, color, table without trash |
| `kpdemo_category_translations` | Category, language (`en`, `ca`, `es`), title and description | Translated fields (`setTranslations`) |
| `kpdemo_events` | Category, title, short description, long description, start, end, venue, capacity, price, audience, poster, status, creator | 1-N relations, date and time, decimal, multiselect (audience, JSON), image, range filters |
| `kpdemo_attendances` | User, event, status (`registered`, `attended`, `absent`, `cancelled`), registration date and notes | Join table with its own data: it has its own CRUD and also works as an N-N relation |
| `kpdemo_user_interests` | User and category | Pure N-N relation, editable from the form |

The tables are created with the **migrations** in [src/Demo/Database/Migrations](../src/Demo/Database/Migrations), and the sample data with the **seeder** [src/Demo/Database/Seeds/DemoSeeder.php](../src/Demo/Database/Seeds/DemoSeeder.php). The seeder is deterministic (it always generates the same data) and creates the avatars and posters with GD.

---

## Pages and features

All URLs start with `/kpcrudy-demo/`. The controllers are in [src/Demo/Controllers](../src/Demo/Controllers).

Every demo URL uses **masked ids** ([`maskIds`](../docs/functions_EN.md#masked-ids) enabled in [CrudConfig](../src/Demo/Config/CrudConfig.php)): `admin/events/edit/Xk3f9QaLm2PwE7` instead of `admin/events/edit/5`. The custom operations (*Duplicate*, *Join*, *Cancel*) are declared with [`addOperation()`](../docs/functions_EN.md) and run on the CRUD's own route (`admin/events/duplicate/{code}`), so kpcrudy decodes the code and checks CSRF, `where()` and permissions before calling them: no extra routes are needed.

The demo also runs with a strict **Content-Security-Policy** (enabled in this project's [app/Config/App.php](app/Config/App.php)): no view uses inline handlers or `style` attributes, and the `<script>`/`<style>` blocks carry CodeIgniter's nonce. Success and error messages of the CRUDs are shown in the layout's alerts (`flashKeys` in [CrudConfig](../src/Demo/Config/CrudConfig.php)).

### Administration (`admin` role; events and categories also `editor`)

#### Users — `admin/users`
[Controllers/Admin/Users.php](../src/Demo/Controllers/Admin/Users.php)

- **Table mode** (`setTable`): the library detects the primary key, timestamps and soft deletes.
- **Trash**: deleting moves the record to the trash, from where it can be restored or permanently deleted.
- **Image** (`fieldType('avatar', 'image')`) with a thumbnail in the list.
- **Password**: stored with `password_hash()`; when editing, it does not change if left blank.
- **Editable N-N relation** (`setRelationNN`): the user's interests.
- **Virtual columns** (`callbackColumn`): full name and number of registrations.
- **Rules with `{id}`**: `is_unique[kpdemo_users.email,id,{id}]` ignores the record being edited.
- **Read-only field** when editing (`readonlyFields`): the username.
- **Per-record permission** (`setPermission('delete', fn)`): you cannot delete yourself.
- **Hook** `beforeUpdate`: you cannot remove your own administrator role.
- **Custom bulk actions**: activate and deactivate.
- **Per-row link** to the user's registrations, using URL filters.
- **CSV import** (`enableImport(['key' => 'username'])`): adds new users and updates existing ones by username. Passwords are stored hashed and interests are given by name (`Music, Sports`).

![Users](../screenshots/03-usuaris.png)

#### Categories — `admin/categories`
[Controllers/Admin/Categories.php](../src/Demo/Controllers/Admin/Categories.php) · [Models/CategoryModel.php](../src/Demo/Models/CategoryModel.php)

- **Model mode** (`setModel`): uses the model's validation, messages and timestamps.
- **Translated fields** (`setTranslations`): title and description in English (required), Catalan and Spanish, stored in `kpdemo_category_translations`; one tab per language in the form and a badge per language on the detail page.
- **Central permissions** (`setResource('categories')`): editors can view and edit, but not add or delete.
- Table **without `deleted_at`**: there is no trash and deleting is permanent.
- **Color** field type.
- **Hook** `beforeDelete`: a category that has events cannot be deleted.
- No bulk actions or export (`unsetBulk`, `unsetExport`).

#### Events — `admin/events`
[Controllers/Admin/Events.php](../src/Demo/Controllers/Admin/Events.php)

- **1-N relations** with a template (`'{first_name} {last_name}'`): category and creator.
- Read-only **N-N relation**: attendees on the detail page and in the export.
- **Image, date and time, decimal, number, textarea and select** types.
- **Files in subfolders** (`subdir` option): each poster is stored in `posters/{year}/{month}/` according to the event date, and the field stores the relative path (`2026/11/abc123.png`). User avatars, on the other hand, all go into the same folder, so both cases can be compared.
- **Filters** by list (category, status) and by **range** (date, price).
- Calculated **occupancy column** with a progress bar.
- `callbackColumn` for the status and the price, and `callbackExport` for the price in the CSV.
- **Hooks**: `beforeInsert` assigns the creator and checks that the end is after the start.
- **Custom operation** with confirmation: *Duplicate* (`addOperation('duplicate', ...)`), served from `admin/events/duplicate/{code}`; it opens the copy with `$crud->url('edit', $id)`.
- **Multiselect** field (`audience`): several values stored as JSON in one column, with a list filter.
- **Central permissions** (`setResource('events')` and [DemoPermissions](../src/Demo/Libraries/DemoPermissions.php)): the editor sees fewer buttons (no *Attendees*, *Delete*, *Import* or *Cancel*) and can only edit and publish the events they created (duplicate one to try it).
- **`permission` option** on actions and bulk actions: *Publish* only receives the ids the user can publish.
- **`hideFields()`**: editors do not see the attendees or the creator of the events anywhere (list, details, CSV export, search).
- **Permission catalogue**: in development, `DemoPermissions` compares `permissionCatalogue()` with its declared operations and fails if the CRUD asks about one that is not declared.
- **`afterWrite()` hook**: the last change (form, bulk action or import) is shown on the home page.
- Occupancy bar with a `<progress>` element, without `style` attributes (CSP).
- Custom **bulk actions**: publish and cancel.
- **Header button** linking to the public agenda.
- **Signed links** to the [shared agenda](#shared-agenda--sharedagenda): the *Share agenda* header button and the *Share* row action (visible only on published, upcoming events) open, in a new tab, a link valid for 7 days that can be sent to anyone.
- **Export columns** different from the list columns (`exportColumns`).
- **CSV import** by id: you can use *Export CSV*, edit the file in a spreadsheet and import it with *Update the record if its "Id" already exists*. Categories and statuses are read by their text, and dates in the display format.
- `callbackImport`: the file can use `Free` as the price.

![Event detail page](../screenshots/05-esdeveniment-fitxa.png)

#### Attendance — `admin/attendances`
[Controllers/Admin/Attendances.php](../src/Demo/Controllers/Admin/Attendances.php)

- CRUD on a **join table with its own data**.
- Relations with **filtered and sorted options** (`where`, `order`): only active users and events that are not drafts.
- **Different fields for adding and editing**, with user and event read-only when editing.
- **Default values** (`setDefault`).
- **Hook** `beforeInsert`: prevents duplicates and checks the capacity.
- **List without page reloads** (`ajaxList()`): the filter options are loaded when the panel is opened. The events list also searches while typing.
- **Linkable filters**: reached from users and events with `?f[user_id]=…` or `?f[event_id]=…`. These actions use `{id}`, the real id, because filters work with the real values.
- Custom **bulk actions**: mark as attended or absent.

![Attendance](../screenshots/09-assistencia.png)

### User area (any logged-in user)

#### Agenda — `agenda`
[Controllers/Agenda.php](../src/Demo/Controllers/Agenda.php)

- **Read-only** (`readOnly`) on the same table as the administration.
- `where()`: only **published and upcoming** events, also on the detail page and in the export.
- **Custom operation** *Join* (`addOperation`), **visible only** if there are places left and you are not registered. It works on a read-only CRUD and only for the events allowed by `where()`; errors go back with `$crud->backToList('danger', ...)`.
- **Calculated columns** for the logged-in user (free places, my registration). The data is calculated once before the CRUD, to avoid one query per row.

![Agenda](../screenshots/12-agenda.png)

#### My registrations — `my/attendances`
[Controllers/MyAttendances.php](../src/Demo/Controllers/MyAttendances.php)

- `where('user_id', …)`: users only see and modify their own registrations.
- **Conditional custom operation** *Cancel*: only active registrations for upcoming events.
- **Safe bulk action**: the identifiers it receives are already limited by the CRUD's `where()`.

#### My profile — `profile`
[Controllers/Profile.php](../src/Demo/Controllers/Profile.php) · [Views/kpcrudy/profile/show.php](../src/Demo/Views/kpcrudy/profile/show.php)

- **Single-record CRUD**: `where('id', logged-in user)`. Changing the id in the URL does not give access to any other profile. The detail page URL is built with `Demo::maskId()`.
- **Custom theme** `profile`: it only replaces `show.php`; the other templates are those of the `bootstrap5` theme.
- `setBackUrl()`: after saving, you go back to the profile detail page.
- **Limited fields**: users cannot change their role or username.
- **Editable N-N**: my interests. The photo and password can also be changed.

![Profile](../screenshots/14-perfil.png)

### Without logging in (with a signed link)

#### Shared agenda — `shared/agenda`
[Controllers/Shared.php](../src/Demo/Controllers/Shared.php)

A read-only agenda that anyone can open **without logging in**, but only with a **signed link** and until it expires. The route is registered outside the login group (in [Demo.php](../src/Demo/Demo.php), with only the CSRF filter), and what protects it is the signature.

- **How to get the link**: in *Events* (`admin/events`), the **Share agenda** header button gives the link to the whole agenda, and the **Share** row action the link to a single event (`shared/agenda/show/{code}`). They are created by `Shared::link()` with `Crud::signUrl()`, valid for **7 days** (`Shared::TTL`). One can also be created from the command line with `kpcrudy:signurl` (see [Other commands with the demo](#other-commands-with-the-demo)).
- `requireSignature('*')`: every operation needs a valid signature. The links the CRUD generates (pages, details, search) are signed automatically and expire together with the link used to enter.
- Only the **path** is signed (`lockQuery: false`): the visitor can search, sort and change pages, but cannot change the event or the expiry.
- `where()`: only **published and upcoming** events. This is what limits what can be seen, not the signature.
- `readOnly()`, `unsetTrash()`, `unsetBulk()` and `unsetExport()`: nothing can be added, edited, deleted or exported, and there is no trash.
- `setLayout('default')`: it is shown with the library's basic layout, without the demo menu, because the visitor is not logged in.

**What the visitor can do**: see the list, search, sort, page and open the details of each event (with a single-event link, only that event, with no way back to the list). **What they cannot do**: enter without the link or with a modified link (*This link is not valid.*), use it after it expires (*This link has expired.*), see drafts, past events or any other demo page, or change anything.

---

## How it is built

Everything is in [src/Demo](../src/Demo), with the `Kpcrudy\Demo` namespace:

| Element | File |
|---|---|
| `kpcrudy:demo` command | [src/Commands/Demo.php](../src/Commands/Demo.php) |
| Installation and uninstallation | [Installer.php](../src/Demo/Installer.php) |
| Names, routes, URLs and folders | [Demo.php](../src/Demo/Demo.php) · [src/Config/Routes.php](../src/Config/Routes.php) |
| Configuration of the demo CRUDs (layout, themes, pagination, masked ids) | [Config/CrudConfig.php](../src/Demo/Config/CrudConfig.php) |
| Layout with menu and code panel | [Views/layouts/main.php](../src/Demo/Views/layouts/main.php) |
| Code panel (outside the controllers, so they only contain the CRUD code) | [Config/Showcase.php](../src/Demo/Config/Showcase.php) · [Controllers/BaseController.php](../src/Demo/Controllers/BaseController.php) |
| Simple session-based authentication | [Libraries/Auth.php](../src/Demo/Libraries/Auth.php) · [Filters/AuthFilter.php](../src/Demo/Filters/AuthFilter.php) |
| Central permissions (admin, editor, user) | [Libraries/DemoPermissions.php](../src/Demo/Libraries/DemoPermissions.php) · [Filters/StaffFilter.php](../src/Demo/Filters/StaffFilter.php) |
| Content-Security-Policy of this project | [app/Config/App.php](app/Config/App.php) · [app/Config/ContentSecurityPolicy.php](app/Config/ContentSecurityPolicy.php) |

Each controller creates the CRUD with `new Crud(new CrudConfig())`, so the demo neither depends on nor modifies the project's `app/Config/Kpcrudy.php`.

### Security

- All forms and POST actions (logout included) carry the CSRF token. The demo filters extend `CodeIgniter\Filters\CSRF` ([CsrfFilter](../src/Demo/Filters/CsrfFilter.php)): they verify the token if the project does not have the global `csrf` filter, and do nothing if it does (it is enabled in this project).
- The public pages (login, logout and the shared agenda) use `CsrfFilter`, the user pages `AuthFilter`, events and categories `StaffFilter` (administrators and editors; what each can do inside is decided by `DemoPermissions`) and the other administration pages `AdminFilter`, one filter per route: since the class is used, there is no need to register any alias in `app/Config/Filters.php`.
- The user is reloaded on every request (also in worker mode): if an administrator deactivates them or moves them to the trash, they lose access instantly. On logout, the session gets a new id.
- The demo session uses its own key (`kpdemo_user_id`) and does not interfere with the project's login.
- **Masked ids** in every URL (`CrudConfig::$maskIds = true`): a forged or altered code, or a numeric id in the URL, is treated as a record that does not exist. The demo has its own masking key, stored in the marker file `writable/kpcrudy-demo.json`, so it neither uses nor creates the project's key and uninstalling it leaves nothing behind. To find which record a code refers to, or which code a record has, pass the demo configuration to the commands; the context is the table name:

  ```bash
  php spark kpcrudy:unmaskid kpdemo_events <code> --config "Kpcrudy\Demo\Config\CrudConfig"
  php spark kpcrudy:maskid kpdemo_users 1 2 3 --config "Kpcrudy\Demo\Config\CrudConfig"
  ```
- **Shared agenda** without login: it only opens with a link signed with the demo key (`requireSignature('*')`), which expires after 7 days and cannot be extended or modified. To check a link someone says does not work:

  ```bash
  php spark kpcrudy:checkurl "<url>" --config "Kpcrudy\Demo\Config\CrudConfig"
  ```
- Authentication is deliberately minimal because the focus is the library: you log in without a password by choosing the user. **Never use it outside a test environment.** In a real project, use [CodeIgniter Shield](https://shield.codeigniter.com/).
