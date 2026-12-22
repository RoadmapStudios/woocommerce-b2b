# Multiple customer groups — design

Date: 2026-12-22 · Target version: 4.3.0

## Intent

Shop owners need to put one customer in more than one B2B group. Today a site does this with a custom snippet: it stores extra groups in user meta, keeps a site-wide priority list, and hooks `wcb2b_get_customer_group` to pick one group. This work builds that behaviour into WooCommerce B2B itself. It adds an admin UI and REST API support for reading and writing a customer's groups, so the snippet can be deleted.

The model stays **one winning group**. A customer can belong to several groups, but only the highest-priority one applies, and it decides everything: prices, discounts, visibility, gateways, shipping, tax and the group saved on the order. Prices are never combined across groups.

## Goals

- A customer has one primary group (the existing `wcb2b_group` user meta) plus any number of additional groups.
- Each group has an integer **priority**. The winning group is the customer's group with the highest priority. Ties go to the lowest group ID.
- Admins can set additional groups on the user profile and set priority on the group edit screen and in the Groups list.
- REST: `/wc/v3/customers` reads and writes a customer's primary and additional groups and reports the active group. `/wc/v3/groups` reads and writes priority.
- A one-time database update copies the snippet's data (`_wcb2b_mg_groups` user meta and the `_wcb2b_mg_priority` option), so the result is the same once the snippet is removed.

## Non-goals

- Combining or "best of" pricing across groups.
- A priority that differs per customer. Priority is a property of the group.
- Changes to Sales Agents or Warehouses add-ons. They read `wcb2b_group` directly and keep seeing the primary group.
- Letting customers see or switch their own groups.
- A bulk action for additional groups on the Users screen. The existing bulk action still sets the primary group.

## Anti-goals (failure even if it "works")

- **Any behaviour change for a store that uses no additional groups.** With no additional groups, `wcb2b_get_customer_group()` must return exactly what it returns today, for every role and every case, including guests, non-customer roles, missing or deleted groups, and `$original = true`.
- **Breaking REST clients that read `wcb2b_group`** on customers. Its shape and meaning (the primary group) stay as they are.
- B2B pricing for users without the customer role, which the snippet allowed. Additional groups apply only where the primary group would: users that pass `wcb2b_has_role( $user_id, 'customer' )`.

## Constraints

From CLAUDE.md: PHP 7.4 syntax, WordPress code style, a docblock on every method, no renaming of existing options, meta keys or hooks. New keys must be added to `wcb2b_uninstall()`. The package must work in both plugin mode and package mode.

## Approaches considered

1. **Site-wide ordered list of group IDs** (as in the snippet), stored as an option. One place shows the whole order, but the list goes stale when groups are created or deleted, and a REST client must rewrite the whole list to move one group.
2. **Priority number on each group** — **chosen by the user.** New groups rank last on their own, deleted groups drop out, and one REST call reranks one group. The cost is that the full order is visible only in the Groups list, sorted by priority.
3. Turning `wcb2b_group` itself into an array was ruled out. Add-ons and nine places in this codebase read it as a single ID, and the plugin's constraints forbid reshaping meta keys.

## Design

### Data

| What | Where | Notes |
|---|---|---|
| Primary group | user meta `wcb2b_group` (unchanged) | Still set by the profile select, bulk action, registration, automatic group change and group deletion |
| Additional groups | user meta `wcb2b_additional_groups`, **one row per group ID** (non-unique `add_user_meta`) | One row per ID, so the Users list filter can use an exact `meta_query`, and deleting a group can remove its rows with `delete_metadata( 'user', 0, 'wcb2b_additional_groups', $group_id, true )` |
| Priority | the group post's `menu_order` (int) | **Higher number wins.** Default 0, so new and existing groups tie and the lowest ID breaks the tie, the same rule the snippet uses for unlisted groups |

The primary group is never stored as an additional group. Saving removes duplicates.

### Resolution: `wcb2b_get_customer_group( $uid = false, $original = false )`

The existing body stays. One step is added after the primary group is found, before `$original` is checked and before the filter runs:

1. Guest (user ID 0) → guest group, as today.
2. Not a customer role → `false`, as today. Additional groups are never read.
3. Candidates = the primary group (if set and it passes the existing exists check) + every additional group that passes the same check.
4. No candidates → guest group, as today (a customer with no group).
5. Otherwise the candidate with the highest `menu_order` wins, with the lowest ID winning ties. The guest group is left out of the ranking whenever another candidate exists: it means "no B2B group", and as the oldest group it would otherwise win every tie at the default priority. *(Added after the final review.)*
   The result is returned as a string, the same type as a group read from meta, because several callers compare it strictly with the `wcb2b_guest_group` option.
6. A new filter `wcb2b_resolve_customer_group( $group_id, $candidate_ids, $user_id )` can override the choice, as the snippet's `wcb2b_mg_resolved_group` did. It runs only when there was more than one candidate.
7. `$original = true` returns the resolved group without running `wcb2b_get_customer_group`. The group simulator compares against this "real" group, which is now the resolved one.
8. The existing `wcb2b_get_customer_group` filter runs last, unchanged, so the group simulator and third-party filters keep working.

Order meta `_wcb2b_group` and every other caller pick up the resolved group automatically.

### Direct reads of `wcb2b_group` that change

- `[wcb2b_terms_conditions]` shortcode (`class-wcb2b-shortcodes.php`) and the RRP displays (`wcb2b_display_rrp`, `wcb2b_display_variation_rrp`) → use `wcb2b_get_customer_group()`. They describe what the customer is shown, so they must follow the winning group.
- Unchanged, because they mean the primary group: the new-user admin email, the REST `wcb2b_group` field, the user profile select, and the Users list sort.

### Admin UI

- **User profile** (`includes/views/html-admin-user.php`, customer role only, inside the existing B2B card):
  - Keep the "Group" select.
  - Add an "Additional groups" multi-select, listing published groups except the primary.
  - Add a read-only line "Active group: *name*" showing the resolved group.
  - Save in `user_profile_update()`, keeping only valid group IDs, without duplicates and without the primary.
- **Group edit screen**: a "Priority" number field in the existing group metabox, saved to `menu_order`, with help text "Higher numbers win when a customer belongs to several groups."
- **Groups list**: a sortable "Priority" column.
- **Users list**:
  - The Group column shows the primary group, followed by the additional groups.
  - The "filter by group" dropdown matches customers whose primary **or** additional group is the selected one.
- **Group deleted (trashed)**:
  - The existing reassignment of primary groups stays.
  - Also remove the trashed group from every user's additional groups.

### REST

**`/wc/v3/customers`** (single, list and batch, through WooCommerce's customer controller filters):

| Field | Read | Write |
|---|---|---|
| `wcb2b_group` | Unchanged: `{ id, name, discount }` of the primary group, or `[]` | **New:** an int group ID sets the primary group; `0` clears it |
| `wcb2b_additional_groups` | **New:** `[ { id, name, discount, priority } ]` | **New:** array of group IDs; **replaces** the whole set; `[]` clears it |
| `wcb2b_active_group` | **New:** same shape as `wcb2b_group`, for the resolved group (`[]` when none) | read-only |

- An unknown or non-group ID in either writable field → `400` error `wcb2b_rest_invalid_group`, and nothing is written for that customer.
- Both fields also accept the shapes the API returns (`{ id, ... }` objects, `[]` for no group), so a client can write back what it read. *(Added after the final review.)*
- Batch requests (`/customers/batch`) skip argument validation and ignore field errors. Each update callback therefore checks both group fields of the request before writing either, so invalid input writes nothing, but the batch item still reports success. *(Added after the final review.)*
- Writes to a user who is not a customer role are refused with `400` `wcb2b_rest_not_customer`, except empty values (`0`, `[]`), which change nothing.
- All three fields appear in the endpoint schema.

**`/wc/v3/groups`**: responses get `priority` (int, the `menu_order`). Create and update accept `priority` (int). Existing fields are unchanged.

### Migrating the snippet's data

Add `'4.3.0' => array( 'wcb2b_migrate_additional_groups_430' )` to `WCB2B_Install::$db_updates`, so it runs through the existing update notice and queue.

- For each user with `_wcb2b_mg_groups`, add each valid group ID, except the primary, as a `wcb2b_additional_groups` row.
- If the `_wcb2b_mg_priority` option holds n group IDs, set their `menu_order` to n, n−1, …, 1 in list order. Groups not in the list keep `menu_order` 0. This matches the snippet, where unlisted groups rank last.
- Leave the snippet's meta and option in place, so nothing is lost if the update is rolled back. Running the update a second time must not create duplicate rows.
- If the snippet is still active after the update, its result matches the native one, so the order in which the snippet and the update happen doesn't matter.

### Other touch points

- `wcb2b_uninstall()`: delete `wcb2b_additional_groups` user meta. `menu_order` goes away with the group posts.
- `hide_protected_meta()` list: add `wcb2b_additional_groups`.
- Version 4.3.0 in the plugin header, `WooCommerceB2B::$version` and the `@version` docblocks of changed files.

## Known interaction, accepted

**Automatic group change** (total-spent rules) sets the primary group. If a customer also has an additional group with a higher priority, the upgrade has no visible effect until that group is removed or reranked. This is consistent with "highest priority wins", and the user-profile "Active group" line makes it visible. To give the rule-based group precedence, give that group a higher priority.

## Left to the builder

- How to cache resolution within a request, and how to invalidate it on meta or `menu_order` changes. It must be correct when a REST request writes groups and then builds its response.
- Which WooCommerce customer controller hooks to use for validate-then-write and for the schema. The requirement is that invalid input writes nothing.
- The multi-select widget (plain `<select multiple>` or WooCommerce's `wc-enhanced-select`).
- Whether priority also goes in the Groups bulk-edit box.
- Unit tests with Brain Monkey for: resolution (with the "no additional groups = today's result" cases pinned explicitly), the REST read and write callbacks and their validation, the migration including the second run, and uninstall. `.pot` regeneration is not required.
