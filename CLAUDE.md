# CLAUDE.md

This file provides guidance to Claude Code when working with this repository.

## Domain & business context (read before touching domain behavior)

- **[`.docs/DOMAIN.md`](.docs/DOMAIN.md)** — the authoritative business/domain decision
  record (glossary, business rules with rationale, dated decision log). When a business
  decision is made or changed in a session, **update that file** (section + decision log).
- **[`.docs/rebuild/PLAN.md`](.docs/rebuild/PLAN.md)** — status board + orchestration
  protocol of the 2026-07 domain rebuild; per-stage specs in `.docs/rebuild/stages/`.

Must-know invariants (details in DOMAIN.md):

- **soutěž = `Competition`** (users' central unit), **zdroj zápasů = `MatchSource`**
  (`curated` admin-managed / `private` hidden internal of a from-scratch competition).
  Conflating these is the classic mistake.
- **1 credit = 1 Kč.** All prices are constants in one config class — never literal numbers.
- **Premium XOR boosts** per competition via the single `monetization` column.
- Tips lock at competition start; matches added later get their own deadlines;
  „Měnit tip" entitlement = until 1 h before **that match's own** kickoff (per match, not per day).
- Rules/points are configured **per competition**, matches/results live on the source.
- Never the word „sázka"; no gambling mechanics, no payouts; entry fees are burned credits.
- Stack reality: PHP 8.5, Symfony 8.2 (Symfony UX 3), PostgreSQL 17 (older docs may claim less).

## Commands for Development

All commands must be run inside Docker:

```bash
# composer quality = phpstan (level 8) + UNIT tests only — fast, no DB. Run before committing.
docker compose exec web composer quality

docker compose exec web composer cs:fix            # Fix code style (run first)
docker compose exec web composer cs:check          # Check code style
docker compose exec web composer phpstan           # Static analysis (level 8)
docker compose exec web composer test:unit         # Unit tests (tests/Unit)
docker compose exec web composer db:reset          # Drop → create → migrate → load fixtures
docker compose exec web bin/console doctrine:migrations:diff   # Generate a migration after entity changes
```

**Running tests — mind the OOM.** `composer quality` does NOT run the integration suite.
Run integration tests **in chunks per subdirectory** — a single `phpunit tests/` (or a huge
ad-hoc selection) exhausts memory and dies with exit 137:

```bash
docker compose exec web vendor/bin/phpunit tests/Integration/Command
docker compose exec web vendor/bin/phpunit tests/Integration/Query
# …then Event, Portal, Admin, Auth, Invitation, Public, Webhook, Console, Service, and the rest
docker compose exec web composer test            # the project's OWN full-suite script (vendor/bin/phpunit);
                                                 # CI runs this. If it OOMs locally, fall back to chunks.
```

**Local worker (async).** The prod worker is a compose profile, off by default. To exercise
async delivery locally (emails, notification delivery, per-competition snapshot fan-out):

```bash
docker compose --profile worker up worker    # runs: messenger:consume async
```

The recurring domain jobs are NOT on the worker — they are host-cron console commands. Run
them by hand to exercise them:

```bash
docker compose exec web bin/console app:premium:reconcile            # every 5 min in prod
docker compose exec web bin/console app:matches:sync --dry-run       # every 5 min in prod (feed pipeline)
docker compose exec web bin/console app:guess-reminders:send         # hourly in prod
docker compose exec web bin/console app:match-digests:send           # hourly at :10 in prod (e-mail digests + daily summaries)
docker compose exec web bin/console app:leaderboard:capture-snapshots # 03:00 Europe/Prague in prod
docker compose exec web bin/console app:matches:check-results --dry-run # daily 08:00 Prague: played matches without a result → Sentry + admin mail
```

## Architecture Overview

### CQRS with Symfony Messenger

Three buses, wired in `config/packages/messenger.php` (PHP config, not YAML):

**Command Bus** (`command.bus`, the default bus): write operations. Middleware chain
`DispatchDomainEventsMiddleware` → `doctrine_transaction` (auto-flush on success, rollback on
exception) → `validation`.

**Query Bus** (`query.bus`): read operations via the `App\Query\QueryBus` class (NOT
`MessageBusInterface`) — type-safe results via PHPStan generics (`QueryMessage<Result>`).
Queries return DTOs, never entities.

**Event Bus** (`event.bus`): domain events, zero-or-more handlers (`allow_no_handlers`). Same
`DispatchDomainEventsMiddleware` + `doctrine_transaction` — side effects (emails, notifications,
premium charges, snapshots) run in their own committed transaction AFTER the triggering command
commits.

### Recurring jobs (host cron, not symfony/scheduler)

The recurring domain jobs run as standalone console commands in `src/Console/`
(`#[AsCommand]`), each a thin wrapper dispatching a command-bus message or calling one
service — no business logic in a console class: `app:premium:reconcile` (every 5 min),
`app:matches:sync` (every 5 min), `app:guess-reminders:send` (hourly),
`app:match-digests:send` (hourly at :10 — historical name; it sends every one-for-many
notification mail, alias `app:email-digests:send`), `app:leaderboard:capture-snapshots`
(03:00 Europe/Prague), `app:matches:check-results` (daily 08:00 Prague — played matches still
without a result: ERROR → Sentry issue, mail to every admin, exit 1). They are invoked by **host cron**
(lily.srv `apps/wtips/cron.d/wtips` per D30, wrapped by `lily-cron-run` + `sentry-cli monitors`
for ops visibility/monitorability) — NOT by symfony/scheduler, which was removed. Each cron
entry runs `docker compose run --rm messenger-consumer bin/console app:…`; keep the command
names stable (the cron.d file references them). No in-app `Schedule`, no `scheduler_default`
transport.

### Directory Structure

```
src/
├── Command/        # Commands (final readonly DTO) + Handlers; returns entity or void
├── Console/        # Host-cron console commands (app:premium:reconcile, app:guess-reminders:send, app:leaderboard:capture-snapshots)
├── Controller/     # Single-action controllers (route at class level)
│   ├── Admin/      # ROLE_ADMIN area (^/admin firewall + voters)
│   └── Portal/     # Authenticated user area — every class carries #[IsGranted('ROLE_USER')]
│                   # (no /portal URL prefix; the URLs are flat and Czech)
├── Entity/         # Domain entities, PHP property hooks, recordThat() events (26 entities)
├── Enum/           # Enums (UserRole, CompetitionMonetization, CreditTransactionType, BoostType, …)
├── Event/          # Domain events + #[AsMessageHandler] side-effect handlers
├── Exception/      # Domain exceptions with #[WithHttpStatus] (no `Exception` suffix)
├── Form/           # FormData + FormType pairs
├── Middleware/     # DispatchDomainEventsMiddleware
├── Query/          # QueryMessage + Handler (…Query suffix) + Result DTO
├── Repository/     # EntityManager composition (NO ServiceEntityRepository, no flush)
├── Rule/           # Scoring rules (#[AsRule]; binary/count evaluators × configured points)
├── Service/        # Domain services (see below)
├── Twig/           # Twig extensions + Live Components
├── Value/          # Immutable value objects (PeriodScores, GuessScorerInput, MatchEventInput)
└── Voter/          # Security voters (Competition, MatchSource, SportMatch, Guess, Leaderboard, …)
```

### Domain services (`src/Service/`)

- **`Competition/CompetitionMatchProvider`** — the matches a competition includes (mode
  `all`/`subset`/`teams`, playoff filter); the single answer to "what's in this competition".
  Mode `teams` = every source match where a `CompetitionTeamFilter` team plays home/away
  (dynamic, playoff always in). Teach this ONE service a new mode and every read surface follows
  — both `applyCompetitionMatchFilter` (competition-scoped) and `applyRowLevelCompetitionMatchFilter`
  (cross-competition) must learn it, or cross-competition surfaces leak/drop rows.
- **`Competition/CompetitionEntitlements`** — deadline-INDEPENDENT entitlement: `canChangeTips`,
  `isEntitledToDistribution/OthersTips` (premium toggles or the buyer's own boost). **Managers
  and admins get NO free pass** — an organizer plays too, so they buy like anyone else
  (revertible knob: `$managersSeeTipsForFree`, wired in `config/services.php`). On-behalf
  tipping shows only whether a member's tip is filled, never the scores.
- **`Competition/TipVisibilityGate`** — composes the entitlement with the userless deadline: a
  viewer sees others' tips iff entitled OR past that match's deadline.
- **`Competition/TipStatsProvider`** — batch-resolves the „Jak tipují ostatní?" surface (bar
  when entitled, locked buy-placeholder when not) for a whole page. Every match-listing template
  renders it via `<twig:Match:TipStats>`; **never resolve one per row** — the provider costs
  O(competitions), the per-match query would be an N+1. The surface and the booster that
  unlocks it share ONE name, from `BoostType::label()` — see DOMAIN.md §Monetization.
- **`EffectiveTipDeadlineResolver`** — per-match effective tip deadline: extend-only `max()` of
  competition lock / late-added kickoff / „Měnit tip" window / manager override.
- **`Notification/Notifier`** — THE entry point for a notification: writes one `Notification`
  per delivery and mails it now, queues it for a digest, or neither — as decided by
  **`Notification/NotificationPolicy`** (muted soutěž → per-type × channel preference → the
  user's e-mail frequency → the type's `EmailTiming`). **`Notification/NotificationMailer`** is
  the only sender of notification mail (it adds the no-login unsubscribe links and the
  `List-Unsubscribe` headers). Never mail a notification from a handler. See
  [emails](.docs/features/emails.md).
- **`Credits/PricingConfig`** — the single home for every credit price (never scatter literals).
- **`Team/TeamResolver`** — the single home for the hybrid team-scope rule: a match/import/picker
  team NAME resolves to a `Team` — curated source → shared GLOBAL directory (find-or-create),
  private source → LOCAL team of that source. `findExisting()` is the create-free variant (reassign
  guard + import „nový tým" badge). `Team.homeTeam/awayTeam` on the match are FKs; renaming a team is
  free, only reassigning a match to a *different* team is guarded (`SportMatchTeamsLocked`). Monogram
  (contrast-safe) via `Value/TeamMonogram`; query DTOs carry `Value/TeamView`. See [team-picker](.docs/features/team-picker.md).

### Entities (30)

`User`, `Sport`, `Team`, `MatchSource`, `SportMatch`, `Player`, `MatchEvent`, `Competition`,
`CompetitionMatchSelection`, `CompetitionTeamFilter`, `CompetitionMatchSetting`,
`CompetitionRuleConfiguration`, `Membership`, `CompetitionInvitation`, `Guess`, `GuessScorer`,
`GuessEvaluation`, `GuessEvaluationRulePoints`, `LeaderboardSnapshot`, `LeaderboardTieResolution`,
`CreditWallet`, `CreditTransaction`, `CreditPurchase`, `CompetitionPremiumCharge`, `BoostPurchase`,
`Notification`, `NotificationPreference`, `NotificationSettings`, `EmailLog`, `ResetPasswordRequest`.

## Key Patterns

### Entities (PHP 8.4 Property Hooks)

```php
#[ORM\Entity]
class User
{
    #[ORM\Column]
    public private(set) \DateTimeImmutable $updatedAt;

    public function __construct(
        #[ORM\Id]
        #[ORM\Column(type: UuidType::NAME, unique: true)]
        private(set) Uuid $id,          // ID passed from outside
        #[ORM\Column(length: 255)]
        private(set) string $name,
        #[ORM\Column]
        private(set) \DateTimeImmutable $createdAt,
    ) {
        $this->updatedAt = $this->createdAt;
    }

    // Behavior methods, NOT setters
    public function updateDetails(string $name, \DateTimeImmutable $now): void
    {
        $this->name = $name;
        $this->updatedAt = $now;
    }
}
```

**Rules:**
- Use `private(set)` for constructor properties, `public private(set)` for updatable fields
- ID generated externally via `ProvideIdentity`, passed to constructor
- Let Doctrine infer types from PHP; use `Types::` constants only when needed (TEXT, DECIMAL)
- Explicit table name only for SQL reserved words (`#[ORM\Table(name: 'users')]`)
- No getters — use property hooks or direct property access
- **Do not write trivial accessor methods like `isX(): bool`, `getX(): T`, `hasX(): bool`.** If the state can be exposed directly, declare the backing field `public private(set)` (or `public readonly` for constructor-only fields) and read the property directly: `$user->isVerified`, NOT `$user->isVerified()`. If the accessor computes something non-trivial (e.g. `hasPassword = null !== $this->password && '' !== $this->password`), use a virtual property with a `get` hook: `public bool $hasPassword { get => ...; }`. Methods like `getUserIdentifier()`, `getRoles()`, `getPassword()` are allowed **only** because Symfony Security interfaces require them.

### Repositories (Composition)

```php
final class UserRepository
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
    ) {}

    public function save(User $user): void
    {
        $this->entityManager->persist($user);
        // NO flush() - doctrine_transaction middleware handles it
    }

    public function findByEmail(string $email): ?User
    {
        return $this->entityManager->createQueryBuilder()
            ->select('u')
            ->from(User::class, 'u')
            ->where('u.email = :email')
            ->setParameter('email', $email)
            ->getQuery()
            ->getOneOrNullResult();
    }
}
```

**Rules:**
- NEVER extend `ServiceEntityRepository`
- NEVER call `flush()` - middleware handles it (except in DataFixtures)
- NEVER use `getRepository()` or `findBy()`/`findOneBy()` - use QueryBuilder
- Use `EntityManager::find()` for ID lookups
- No repository interfaces - inject concrete classes

### Commands

```php
// Command (readonly DTO)
final readonly class CreatePlaceCommand
{
    public function __construct(
        public string $name,
        public string $address,
        public Uuid $ownerId,
    ) {}
}

// Handler
#[AsMessageHandler]
final readonly class CreatePlaceHandler
{
    public function __invoke(CreatePlaceCommand $command): Place
    {
        // Create and persist entity
        // Returns entity or void
    }
}
```

### Queries (Type-Safe)

- Queries never return domain entities - instead returns query result objects (DTO) specific for that query

```php
// Message (implements QueryMessage<ResultType>)
/**
 * @implements QueryMessage<GetDashboardStatsResult>
 */
final readonly class GetDashboardStats implements QueryMessage {}

// Handler (named with Query suffix)
#[AsMessageHandler]
final readonly class GetDashboardStatsQuery
{
    public function __invoke(GetDashboardStats $query): GetDashboardStatsResult
    {
        return new GetDashboardStatsResult(...);
    }
}

// Result DTO
final readonly class GetDashboardStatsResult
{
    public function __construct(
        public int $totalUsers,
        public int $verifiedUsers,
    ) {}
}

// Usage - inject QueryBus, NOT MessageBusInterface
$stats = $this->queryBus->handle(new GetDashboardStats());
// $stats is typed as GetDashboardStatsResult
```

### Domain Events

```php
// Entity records events
class User implements EntityWithEvents
{
    use HasEvents;

    public function __construct(/* ... */)
    {
        $this->recordThat(new UserRegistered(
            userId: $this->id,
            email: $this->email,
            occurredOn: $this->createdAt,
        ));
    }
}

// Event (readonly DTO with occurredOn)
final readonly class UserRegistered
{
    public function __construct(
        public Uuid $userId,
        public string $email,
        public \DateTimeImmutable $occurredOn,
    ) {}
}

// Handler
#[AsMessageHandler]
final readonly class SendWelcomeEmailHandler
{
    public function __invoke(EmailVerified $event): void
    {
        // Side effect
    }
}
```

For delete events, use `#[HasDeleteDomainEvent(EventClass::class)]` attribute on entity.

### Single-Action Controllers

```php
#[Route('/mista', name: 'place_list')]
#[IsGranted('ROLE_USER')]
final class PlaceListController extends AbstractController
{
    public function __construct(
        private readonly QueryBus $queryBus,
    ) {}

    public function __invoke(): Response
    {
        // Single action
    }
}
```

**Rules:**
- Route at class level, NOT method level
- One controller = one route = one `__invoke()` method
- Use `final` modifier
- **URLs are Czech and flat; there is no `/portal` prefix.** Authentication is declared on the
  controller with `#[IsGranted('ROLE_USER')]`, not inferred from the path — `access_control`
  holds a single rule (`^/admin → ROLE_ADMIN`). Every controller under `src/Controller/Portal/`
  carries the attribute. A new route must also be declared in
  `tests/Integration/Security/AnonymousReachabilityTest`, which enumerates, per controller,
  whether an anonymous visitor may reach it — and fails on any route missing from the list.

### Forms (FormData + FormType)

```php
// FormData with validation
final class PlaceFormData
{
    #[Assert\NotBlank]
    #[Assert\Length(max: 255)]
    public string $name = '';

    public static function fromPlace(Place $place): self { /* ... */ }
}

// FormType maps to FormData
final class PlaceFormType extends AbstractType
{
    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => PlaceFormData::class]);
    }
}
```

### Exceptions

```php
#[WithHttpStatus(409)]
final class UserAlreadyExists extends \DomainException
{
    public static function withEmail(string $email): self
    {
        return new self(sprintf('User with email "%s" already exists.', $email));
    }
}
```

## Conventions

- All files: `declare(strict_types=1);`
- Commands, events, DTOs: `final readonly`
- All entity IDs: UUID v7 via `ProvideIdentity` interface
- ID generation: Production uses `RandomIdentityProvider`, tests use `PredictableIdentityProvider`
- **Logging exceptions**: Always use `'exception' => $e` in logger context, never `$e->getMessage()`. Monolog extracts the message, trace, and class automatically from the `exception` key.
- **Never put a double quote inside a `@param` / `@return` description.** PHPStan's phpdoc parser drops that tag's **type** entirely when it meets one, so a correctly annotated parameter is reported as *„has no value type specified in iterable type array"* and the annotation above it looks right. Isolated on 2026-07-30: `src/Query/ListUserMatches/UserMatchItem.php` carried a valid `@param list<string> $competitionIds` whose description quoted a Czech string; removing the quotes turned phpstan green with no change to the type. This codebase writes Czech in comments and Czech uses „…" — so **paraphrase without quotes** (or move the quoted example onto its own non-tag line) rather than fighting the parser. The symptom is misleading: it points at the type, and the type is fine.
- **Naming — prefer domain-oriented names over technical suffixes.**
  - **Interfaces**: NO `Interface` suffix. `interface Rule`, not `interface RuleInterface`. Existing examples: `SoftDeletable`, `EntityWithEvents`, `QueryMessage`, `ProvideIdentity`, `DeleteDomainEvent`, `Rule`.
  - **Exceptions**: NO `Exception` suffix. `UserAlreadyExists`, not `UserAlreadyExistsException`. `SportNotFound`, not `SportNotFoundException`. Existing examples in `src/Exception/`: `UserNotFound`, `UserAlreadyExists`, `UnverifiedUser`, `InvalidCurrentPassword`, `SportNotFound`.
  - Apply this wherever it makes sense: traits, abstract classes, handlers — use the domain word, skip the technical tag. Exceptions to the rule (pun intended) exist only where a framework contract forces a suffix (e.g. Symfony form types end in `FormType`).
- **Migrations are generated, never hand-written.** After changing entities / ORM attributes, run `docker compose exec web bin/console doctrine:migrations:diff` and commit whatever it produces. Hand-written migrations drift from Doctrine's expected schema (custom index names, DB-only defaults, duplicated comments) and break the `migrations-up-to-date` CI check. Only add data-seed `addSql('INSERT …')` statements and the like on top of the generated schema changes; never re-type schema DDL by hand.
- **No `DC2Type` column comments.** In Doctrine 3 DBAL 4+ the `DC2Type:<type>` comment convention is no longer needed — type info comes from the mapping. Let `doctrine:migrations:diff` decide; do not manually add `COMMENT ON COLUMN … IS '(DC2Type:…)'` statements.
- **Express partial unique indexes in the mapping**, not only in SQL. Use `#[ORM\UniqueConstraint(name: '…', columns: ['…'], options: ['where' => '…'])]` at the entity class level (Doctrine 3 DBAL 4+ supports this on PostgreSQL). Otherwise `schema:validate` keeps flagging drift.
- **Never put a Twig comment inside a component's attribute list.** The UX TwigComponent pre-lexer
  parses `<twig:Foo …>` itself, so a `{# … #}` among the attributes is a **parse error**, not a
  comment: *„Expected attribute name when parsing the `<twig:Foo` syntax"*. It takes the page to a
  500 and, because component call sites live in templates, `composer quality` will not catch it —
  it surfaced once as ~20 integration failures that looked unrelated. Put the comment **above** the
  tag instead.
- **A `require-dev` package used from `src/` is invisible until it reaches production.** Every CI
  job installs dev dependencies; the production image is built `composer install --no-dev`. So the
  code passes all four jobs and then throws on the box — the first sign is a 500 or a failing cron,
  never a red build. This bit us on 2026-08-08: `Crawler::filter('tr[class^="type_"]')` in the FAČR
  adapter threw `LogicException: To filter with a CSS selector, install the CssSelector component`
  because `symfony/css-selector` was dev-only. **`symfony/css-selector` is now in `require`**
  (2026-08-09), so `Crawler::filter()` is safe in `src/` — but the trap is the general one, and
  `symfony/browser-kit`, `symfony/stopwatch`, `symfony/maker-bundle` and the profiler are all still
  dev-only. Before using a vendor class in `src/`, check which block of `composer.json` it comes
  from; if it belongs in production, move it to `require` rather than working around it.
- **Lucide / iconify icons must be imported before use.** UX Icons runs with `on_demand: false` and `ignore_not_found: false` in dev (`config/packages/ux_icons.yaml`), so any `<twig:ux:icon name="lucide:foo" />` whose SVG is missing from `assets/icons/lucide/` throws a render-time exception. Before referencing a new icon in a template, import it: `docker compose exec web bin/console ux:icons:import lucide:<name>` (the command accepts multiple names separated by spaces). Commit the generated SVG under `assets/icons/lucide/`. Do NOT hand-write SVGs or flip `ignore_not_found` to silence the error.

## Frontend

### Turbo

Hotwire Turbo is installed but **disabled globally** via `data-turbo="false"` on `<body>` in `base.html.twig`. To enable Turbo on specific elements, add `data-turbo="true"`:

```twig
<form data-turbo="true">...</form>
<a href="..." data-turbo="true">Link</a>
```

### Assets (AssetMapper)

- **Do NOT run `asset-map:compile` in your dev checkout** — that's a production build step. It writes frozen, digested copies of every asset into `public/assets/`, and since Caddy/FrankenPHP serves static files from `public/` directly, those stale copies get served *bypassing PHP entirely*. The result: CSS/JS look frozen at whenever you last compiled, and neither `cache:clear` nor restarting the container fixes it (they never touch the static files).
- **If assets ever look frozen/broken, reset with:** `docker compose exec web rm -rf public/assets`. In dev, AssetMapper generates assets on the fly, so `public/assets/` should not exist (it's git-ignored). Tailwind rebuilds live via the `tailwind` container.
- **If `public/assets` does NOT exist and assets are still stale: `docker compose restart web`.** FrankenPHP worker mode keeps the booted Symfony kernel (and its AssetMapper state) in memory per worker, so after CSS/JS edits some workers can keep serving an old digest/content mix — requests then nondeterministically get fresh or stale assets depending on which worker answers. Verify by curling the `<link>`/importmap URL from a fresh `curl -s localhost:58080/` and grepping for something you just changed.

## Features

Cross-cutting UI / frontend patterns have short usage docs in [`.docs/features/`](.docs/features/). When adding a new reusable pattern (modal, widget, Stimulus controller), drop a brief doc there and link it below.

- [Confirm modal](.docs/features/confirm-modal.md) — Stimulus `confirm` controller for destructive form submissions (replaces `window.confirm()`)
- [Scorer picker](.docs/features/scorer-picker.md) — Stimulus `scorer-picker` controller: tom-select multi-picker inside a `data-live-ignore` LiveComponent island (state via hidden `data-model` input)
- [Team picker & directory](.docs/features/team-picker.md) — first-class `Team` (hybrid scope: global admin directory / local per private source via `TeamResolver`); `team-picker` tom-select (autocomplete + create, name-based, JS-optional); contrast-safe `TeamMonogram` coin via `<twig:TeamFlag :team>`; admin directory at `/admin/tymy`
- [Create-competition wizard](.docs/features/create-wizard.md) — `Competition:CreateWizard` Live Component: 4-step guided flow + reusable `.stepper`/`.step-num`/`.step-bar` dots (`competition_create`); an **admin-only „Typ soutěže" toggle** turns it into the global-competition creator (entry fee, curated-only, skips „Pozvánky", branches to `CreateGlobalCompetitionCommand`). The „Zápasy soutěže" step offers three match-scope modes — **Všechny** / **Podle týmu** (`teams`, a multi-team `team-filter` tom-select) / **Vybrané** (`subset`, private only)
- [Zápasy soutěže — the basket, editable any time](.docs/features/competition-scope.md) — the wizard's step-1 košík is ONE implementation (`ComposesMatchScope` trait + two shared partials) rendered by `Competition:CreateWizard` **and** `Competition:ScopeEditor` at `/souteze/{id}/zapasy`, where a **private** soutěž's organizer adds/removes zdroje at any time (`UpdateCompetitionScopeCommand` reconciles the layers; `ScopeLayerWriter` is the one home of a layer's rows). In-place **match** editing is offered only for the zdroj `OwnMatchesSource` certifies as the soutěž's own — private, organizer-owned, drawn from by no other soutěž
- [Cursor spotlight](.docs/features/cursor-spotlight.md) — cards glow & their border lights up under/near the mouse (`assets/spotlight.js` + app.css "Cursor spotlight" section; `PROXIMITY` toggle)
- [Competition card & filter bar](.docs/features/competition-cards.md) — the ONE `<twig:Competition:Card>` + `<twig:Competition:FilterBar>` shared by the organizer and public grids of `/souteze`, backed by the constant-statement `ListBrowsableCompetitions` query; filters are query params, never JS state; money is always an entry fee, never a prize pool
- [Competition switcher](.docs/features/competition-switcher.md) — `<twig:SoutezSwitcher>`: grouped („Probíhající" / „Ukončené") searchable tom-select over the viewer's soutěže, name + zdroj zápasů + Prague date range; a real GET `<form>` so it works with JS off, hence `route` must be path-parameter-free (`/zebricek?soutez=` resolves and redirects)
- [Pending join intent](.docs/features/join-intent.md) — „I am about to join this soutěž", carried through sign-up **and** the verification-mail round trip. Four public landings (e-mail invitation / shareable link / PIN / global soutěž), one `PendingJoinStore` (session for a visitor with no account, `User.pendingJoin*` once one exists), consumed by `LoginSubscriber`. A link or a PIN never verifies an account; only an e-mail invitation does
- [Form feedback](.docs/features/form-feedback.md) — EVERY form (wired in the form theme's `form_start`) jumps to + focuses + pulses the first invalid field after a rejected submit, shows an error summary (classic: automatic at the top; Live: opt in with `error_summary: this.isValidated`), syncs DOM values into Live models, and swallows double submits. Hand-written `<form>`: add `data-controller="form-feedback"` + `aria-invalid`. Never flash from a Live action that returns `null` — it renders only on the next page load. Sign-up adds nickname/e-mail-typo one-tap fixes and the `signup` rejection log
- [E-maily](.docs/features/emails.md) — ONE mail layout (`emails/layout.html.twig`: light by default + a dark variant, every style inline AND a class, PNG logo, no web fonts), previewed at `/admin/e-maily`. Notification mail is throttled by the player's e-mail frequency (daily summary by default / as it happens / none), a per-soutěž mute and the type's `EmailTiming`, and every one can be left without logging in (`/e-maily/{token}` + the RFC 8058 one-click header). Every attempt to send ANY mail is recorded by `EmailLogRecorder` (mailer events — senders never log) and listed for admins at `/admin/odeslane-e-maily`, links redacted, kept 90 days
- [Pozvat přítele](.docs/features/invite-a-friend.md) — inviting is a **player's** action, not an organizer privilege: `INVITE_MEMBER` is granted to any member while `Competition::$isOpenToInvites` (a global soutěž always; a private one while a PIN or link exists). ONE modal on the competition detail (`#pozvat`). A **global** soutěž is invited into via the public `/souteze/{id}/pozvanka` landing and the invitee pays the entry fee — its invitation writes nothing; the private path's pre-provisioned seat is refused there (`CompetitionIsGlobal::seatCannotBePreProvisioned`)

## Testing

- `tests/Unit/` - Domain logic (no database, fast)
- `tests/Integration/` - Repository/controller tests (uses DAMA DoctrineTestBundle)
- **MockClock**: Tests use fixed time `2025-06-15 12:00:00 UTC` - never use `new \DateTimeImmutable()` (without argument)
- **Fixtures**: Prefer using fixture data over creating test data dynamically. See [.docs/FIXTURES.md](.docs/FIXTURES.md) for reference constants and available test data
- **Full suite**: never run all of `tests/` in one phpunit process inside Docker — it OOMs (exit 137). Run `tests/Unit` + `tests/Integration/<subdir>` chunks.

