---
title: User and group services
---

# User and group services

Since Roadiz 2.8, Core services create, edit and delete users and groups, and change their roles, groups, account
state and chroot, on behalf of an explicit actor, whatever the current security token. The back-office and the
`users:*` commands use them: use them in your own controllers, commands and message handlers instead of flushing
entities and dispatching events by hand.

| Service | Namespace | Purpose |
| --- | --- | --- |
| [`UserManager`](#users) | `RZ\Roadiz\CoreBundle\User` | Create users, edit their identifiers, password, details, account state and chroot, delete them |
| [`UserGroupManager`](#groups) | `RZ\Roadiz\CoreBundle\User` | Create, rename, delete, import and export groups; change the roles of groups and users, and group members |
| [`TwoFactorResetter`](#two-factor-reset) | `RZ\Roadiz\TwoFactorBundle\Security` | Reset the two-factor authentication of a user (`roadiz/two-factor-bundle`) |

## Common contract {#contract}

These services follow the [contract of the application services](../documents-system/application-services.md#contract),
input objects included (`UserInput`, `UserDetailsInput`, `UserSecurityInput`, `GroupInput`): an `Actor`, a `check…()`
without side effect, then the writing method. Planned `changes` are keyed `users/{id}/email`, `groups/{id}/roles`… An
operation without any change writes nothing.

Passwords are write-only: they are never read back, nor part of a violation; a check result reports a given one as a
`{from: null, to: null}` change.

## The last active superadmin {#last-superadmin}

An active superadmin is a user holding `ROLE_SUPERADMIN` (directly or through a group) who is enabled, not locked and
not expired. Any operation that would leave none is refused with a violation, **whoever the actor, the system and
console commands included**:

- disabling, locking or expiring that user (`UserManager::updateSecurity()`), or deleting it;
- taking `ROLE_SUPERADMIN` away from it, or removing it from the group that gives it this role;
- removing `ROLE_SUPERADMIN` from a group, or deleting such a group.

Create or enable another superadmin first. A refused bulk action, or a refused `users:inactive --purge`, changes
nothing: every item is processed in the same transaction.

## Users {#users}

| Methods | Input | Votes |
| --- | --- | --- |
| `checkCreate()`, `create()` | `UserInput`, `list<Group> $groups` | `ROLE_ACCESS_USERS`, `GroupVoter::ASSIGN` on each group |
| `checkUpdate()`, `update()` | `User`, `UserInput` | `UserVoter::EDIT` |
| `checkUpdateDetails()`, `updateDetails()` | `User`, `UserDetailsInput` | `UserVoter::EDIT_DETAIL` |
| `checkUpdateSecurity()`, `updateSecurity()` | `User`, `UserSecurityInput` | `UserVoter::EDIT_SECURITY` |
| `checkUpdateChroot()`, `updateChroot()` | `User`, `?Node` | `UserVoter::EDIT_CHROOT`, `NodeVoter::READ` on a new chroot |
| `checkDelete()`, `delete()` | `User` | `UserVoter::DELETE` |

- **`UserInput`** holds the email, username, locale, a new `plainPassword` (null or empty keeps the current one) and
  the `currentPassword`. The password must match the `User` constraints: 12 to 120 characters, medium strength, and not
  compromised (not checked when the HaveIBeenPwned API cannot be reached).
- **Identifiers**: email and username are unique, and a username cannot be another account's email, nor an email
  another account's username.
- **Own account**: changing your own email, username or password requires `currentPassword`. `checkUpdate()` only
  reports a missing one; `update()` verifies it: a wrong one is a `ValidationFailedException` on `currentPassword`, is
  logged, and counts towards the `current_password` limiter, 5 attempts per 15 minutes and user by default
  (`TooManyRequestsHttpException` beyond). `RoadizCoreBundle` declares it: override it in `framework.rate_limiter`. Catch both when you call `update()` for a user on its own account.
- **Own account without password** (SSO accounts): the same change requires a login less than 5 minutes old in the
  session of the current request (`RZ\Roadiz\CoreBundle\Security\RecentAuthentication`), else a violation on
  `currentPassword`. An API token, a JWT, a message handler or an impersonated session never qualifies. The own account is recognized by id, or by username or email for a token user that is
  not a `User` entity (OpenID).
- **Invitations**: a user created without password is invited by email to set its own (a warning says so).
- **Chrooted managers**: a user created by a chrooted manager (not a superadmin) inherits its chroot, and a chrooted
  manager never sets the password, email or username of another user: it can only invite.
- **Chroot**: never wider than the actor's own: the new chroot must be readable to the actor (its chroot or a
  descendant), and an actor with a chroot may not remove one (violation on `chroot`).
- **Deletion**: nobody deletes their own account; only the system actor can. Inside a bulk deletion, run each
  `delete()` in the same outer `TransactionRunner::run()`, so that users already deleted are no longer counted as
  active superadmins.
- **Security**: `UserSecurityInput` holds `enabled`, `locked`, `expiresAt` and `credentialsExpiresAt`.

```php
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\User\UserInput;
use Symfony\Component\Validator\Exception\ValidationFailedException;

$input = UserInput::fromUser($user);
$input->email = 'new@example.com';
$input->currentPassword = $submittedCurrentPassword; // own account only

$violations = $userManager->checkUpdate(Actor::fromToken($token), $user, $input)->violations;
if (0 === \count($violations)) {
    try {
        $userManager->update(Actor::fromToken($token), $user, $input);
    } catch (ValidationFailedException $exception) {
        $violations = $exception->getViolations(); // wrong current password
    }
}
```

**Events and emails**: user events (`UserCreatedEvent`, `UserUpdatedEvent`, `UserDeletedEvent`, `UserEnabledEvent`,
`UserDisabledEvent`, `UserPasswordChangedEvent`, `UserUsernameChangedEvent`) are still dispatched by the Doctrine
listeners during the flush. `create()` dispatches `UserJoinedGroupEvent` for each group given. Invitation, welcome,
email changed and password changed emails are sent after the commit, never for a rolled-back change. A given password
is always a change (new hash, event, email, tokens revoked), even when it equals the stored one.

## Groups {#groups}

| Methods | Input | Votes | Events |
| --- | --- | --- | --- |
| `checkCreateGroup()`, `createGroup()` | `GroupInput` | `ROLE_ACCESS_GROUPS` | None |
| `checkUpdateGroup()`, `updateGroup()` | `Group`, `GroupInput` | `GroupVoter::EDIT` | None |
| `checkDeleteGroup()`, `deleteGroup()` | `Group` | `GroupVoter::DELETE` | `UserLeavedGroupEvent` for each member, before the removal flush |
| `checkSetGroupRoles()`, `setGroupRoles()` | `Group`, `list<string> $roles` | `GroupVoter::EDIT_ROLES`, each changed role held | None |
| `checkSetUserRoles()`, `setUserRoles()` | `User`, `list<string> $roles` (specific roles, group roles kept) | `UserVoter::EDIT_ROLES`, each changed role held | None |
| `checkSetUserGroups()`, `setUserGroups()` | `User`, `list<Group> $groups` | `UserVoter::EDIT_GROUPS`, `GroupVoter::ASSIGN` on each added or removed group | `UserJoinedGroupEvent`, `UserLeavedGroupEvent` after the flush |
| `checkAddMember()`, `addMember()` | `Group`, `User` | `GroupVoter::EDIT_USERS`, `UserVoter::EDIT_GROUPS` | `UserJoinedGroupEvent` after the flush |
| `checkRemoveMember()`, `removeMember()` | `Group`, `User` | `GroupVoter::EDIT_USERS`, `UserVoter::EDIT_GROUPS` | `UserLeavedGroupEvent` after the flush |
| `checkImport()`, `import()` | `string $json` | `ROLE_ACCESS_GROUPS`, each imported role held, `GroupVoter::EDIT_ROLES` on an existing group gaining roles | None |
| `export()` | `?Group` | `ROLE_ACCESS_GROUPS` | None |

- **Held roles**: only roles the actor holds can be given or taken away (superadmins hold them all): the others are
  listed in one violation on `roles`, as for an import. Giving a group, changing its roles or deleting it requires
  holding every role it reaches, and changing its roles or deleting it requires `UserVoter::EDIT_GROUPS` on each of its
  other members.
- **Unknown roles**: `setGroupRoles()` and `setUserRoles()` refuse a role missing from the role hierarchy, unless the
  group or user already has it; the system actor may give any role.
- **Deletion**: the check warns how many members lose the roles of the group.
- **Import and export**: the JSON list `[{"name": "…", "roles": ["…"]}]`. Groups are matched by name: a new group is
  created with its roles, an existing one gains the roles it lacks, none is taken away. Roles unknown to the role
  hierarchy are imported (exports carry project roles). The whole file is imported in one transaction, or nothing
  (violation paths start with the group index, e.g. `[2][name]`). `GroupsImporter` imports with the system actor, which
  never gives `ROLE_SUPERADMIN` to an existing group having members who are not superadmins: the role is skipped with a
  warning, shown by `install` and `app:install`.
- Every membership change dispatches `UserJoinedGroupEvent` or `UserLeavedGroupEvent`, from the user pages, the group
  pages, the group deletion and `users:roles` alike. Do not dispatch them again after calling the service.

## Two-factor reset {#two-factor-reset}

`TwoFactorResetter` (`roadiz/two-factor-bundle`) resets the two-factor authentication of a user who lost their
authenticator app, so that they log in with their password alone and set it up again.

| Methods | Input | Votes |
| --- | --- | --- |
| `checkReset()`, `reset()` | `User` | `UserVoter::EDIT_SECURITY` (only a superadmin resets its own account or another superadmin) |

- A user without two-factor authentication is a violation.
- The reset is logged with the actor and dispatches `UserTwoFactorChangedEvent` in the transaction: with
  `roadiz/api-bundle`, it revokes the user's personal API tokens. The user is emailed after the commit (the check
  warns about both).
- The back-office user security page shows a *reset* button leading to a confirmation page when the user has
  two-factor authentication. Other bundles add buttons to this page by listening to
  `RZ\Roadiz\RozierBundle\Event\UserSecurityActionsEvent` (`addAction($label, $path, $icon)`), dispatched once
  `USER_EDIT_SECURITY` is granted: listeners still vote what their own action requires.
- Other bundles add tabs to the back-office pages of a user by listening to
  `RZ\Roadiz\RozierBundle\Event\UserTabsEvent` (`addTab($name, $label, $path)`).

## Pages linked in emails {#pages-linked-in-emails}

Set them when RoadizRozierBundle is not installed, or to link your own pages. Each one is a route name or an absolute URL:

```yaml
# config/packages/roadiz_core.yaml
roadiz_core:
    # Choice of a password, linked in the welcome email. `token` is added to the query string.
    passwordResetUrl: 'https://admin.example.com/reset-password'
    # Request of a password reset, linked in the "password changed" email.
    passwordRequestUrl: 'https://admin.example.com/forgot-password'
    # Page displayed after a login link.
    backofficeHomeUrl: 'https://admin.example.com/'
```

The defaults are the routes of RoadizRozierBundle: `loginResetPage`, `loginRequestPage` and `adminHomePage`. When a target is
neither a URL nor an available route:

- the welcome email is not sent, and an error names the setting;
- the "password changed" email is sent without a link;
- a login link redirects to the root of the site.

Public accounts have [their own settings](../optional-bundles/user-bundle.md) (`roadiz_user.password_reset_url`).

## Console commands {#console-commands}

These commands act as the system actor through the services, so they log their changes and dispatch the same events,
and refuse what the services refuse (exit code `1`):

- `users:create`, `users:password` (`UserManager::create()`, `update()`): the password is validated as in the
  back-office. The not-compromised check calls the HaveIBeenPwned API, and is skipped when it cannot be reached: a
  compromised password is then accepted. On a server without outbound access, disable it with
  `framework.validation.not_compromised_password: false`, to avoid waiting for the API.
- `users:enable`, `users:disable`, `users:lock`, `users:unlock`, `users:expire`, `users:unexpire`
  (`updateSecurity()`), `users:delete` and `users:inactive --purge` (`delete()`);
- `users:roles` (`UserGroupManager::setUserRoles()`);
- `users:2fa:disable` (`TwoFactorResetter::reset()`).

`users:duplicates` is read-only: it lists the users whose email is the username of another user (case-insensitive).
Both accounts match the same login identifier, which may resolve to either of them. The command exits with `1`
when it finds any: rename one of the accounts.

## Back-office forms {#back-office-forms}

The back-office binds these forms to the input objects, their new default `data_class`:

| Form | Bound to | Notes |
| --- | --- | --- |
| `RZ\Roadiz\RozierBundle\Form\UserType` | `UserInput` | `user` option: the edited user (`null` at creation), decides which fields are shown; no longer takes a password hasher |
| `RZ\Roadiz\RozierBundle\Form\AddUserType` | `UserInput` | The `groups` field is unmapped: pass the groups to `UserManager::create()` |
| `RZ\Roadiz\RozierBundle\Form\UserDetailsType` | `UserDetailsInput` | |
| `RZ\Roadiz\RozierBundle\Form\UserSecurityType` | `UserSecurityInput` | The `chroot` field is unmapped: save it with `UserManager::updateChroot()` |
| `RZ\Roadiz\RozierBundle\Form\GroupType` | `GroupInput` | |

Form extensions mapping entity properties that the input does not have are no longer saved by the back-office.

```php
$input = UserInput::fromUser($user);
$form = $this->createForm(UserType::class, $input, ['user' => $user]);
$form->handleRequest($request);
if ($form->isSubmitted() && $form->isValid()) {
    $userManager->update($actor, $user, $input);
}
```

## Back-office controllers {#back-office-controllers}

For projects that redefine these services with explicit arguments:

- `UserSecurityController` takes `UserRepository`, `UserManager`, `TransactionRunner`, `TranslatorInterface` and
  `EventDispatcherInterface`;
- `UserRoleController` and `UserGroupController` take `ManagerRegistry`, `UserGroupManager` and
  `TranslatorInterface`;
- `GroupUtilsController` takes `UserGroupManager`, `ManagerRegistry` and `TranslatorInterface`;
- `UserController` and `GroupController` get `UserManager` and `UserGroupManager` from their service locator;
  `UserController` no longer takes a `$useGravatar` argument (`UserManager` sets the default picture);
- `GroupsImporter` takes `UserGroupManager` only;
- the `users:*` commands take `UserManager` or `UserGroupManager`, and `users:2fa:disable` takes `TwoFactorResetter`.

Template overrides: `users/security.html.twig` gets an `actions` variable (buttons added with
`UserSecurityActionsEvent`, the two-factor reset included), and `groups/delete.html.twig` a `warnings` variable.
