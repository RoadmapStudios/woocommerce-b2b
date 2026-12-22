# Multiple Customer Groups Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Let a customer belong to several B2B groups. The group with the highest priority wins. Admin UI and REST API support for this replace the site's custom snippet.

**Architecture:**
- A new non-pluggable helper file, `includes/wcb2b-customer-groups.php`, owns the additional-groups storage (one `wcb2b_additional_groups` user meta row per group) and the priority resolution (group post `menu_order`, highest wins, lowest ID breaks ties).
- `wcb2b_get_customer_group()` calls the resolver only when a customer has additional groups, so the ~80 existing callers are untouched.
- The admin screens, the REST controllers, the DB update and uninstall all go through those helpers.

**Tech Stack:** PHP ≥ 7.4, WordPress ≥ 5.0, WooCommerce ≥ 8.0, PHPUnit 9.6 + Brain Monkey 2.6 (unit tests, no WordPress install).

**Spec:** `docs/superpowers/specs/2026-12-22-multiple-customer-groups-design.md`

## Global Constraints

- Shipped code is PHP 7.4: no `match`, `str_contains`, `?->`, typed properties or constructor promotion.
- WordPress code style: `( $x )` spacing, `array()` not `[]`, a docblock on every function and method, and `defined( 'ABSPATH' ) || exit;` at the top of every new PHP file.
- Don't rename existing options, meta keys or hooks. `wcb2b_group` keeps meaning the **primary** group everywhere, including the REST `wcb2b_group` field.
- New user meta key: `wcb2b_additional_groups`, with one row per group ID (`add_user_meta( $user_id, 'wcb2b_additional_groups', $id, false )`).
- Priority = group post `menu_order` (int). **Higher wins; ties go to the lowest group ID; the default is 0.**
- New filter: `wcb2b_resolve_customer_group( int $group_id, int[] $candidate_ids, int $user_id )`. It runs only when there is more than one candidate.
- REST error codes: `wcb2b_rest_invalid_group` and `wcb2b_rest_not_customer`, both with HTTP status 400.
- New version: `4.3.0`, in the `woocommerce-b2b.php` header, in `WooCommerceB2B::$version`, and in the `@version` docblock of each changed file. Leave existing `_doing_it_wrong(..., '4.2.0')` "since" values alone.
- **Anti-goal:** a customer with no additional groups must get exactly today's result from `wcb2b_get_customer_group()`, including the same return value and type.
- Work on branch `feature/multiple-customer-groups`, not `main`.
- After adding a file under `tests/stubs/`, run `composer dump-autoload` (the stubs are autoloaded by classmap).

## Review Focus

1. **The primary group is deleted while the customer still has an additional group.** The additional group should win, not the guest group. Pinned by `test_deleted_primary_falls_through_to_additional` (Task 1).
2. **A group deleted for good through REST** (`DELETE /wc/v3/groups/{id}?force=true` skips the trash hook, so its meta rows stay). Resolution must ignore the dead ID. Pinned by `test_nonexistent_additional_group_is_ignored` (Task 1).
3. **Messy input from forms and REST:** numeric strings, duplicates, the primary group's ID, non-group post IDs. These should be stored as clean unique ints, never including the primary. Pinned by `test_set_additional_groups_normalizes_input` (Task 1).
4. **One REST request sets `wcb2b_group` to a group that is also in `wcb2b_additional_groups`.** The primary should be stripped from the additional set. Pinned by `test_rest_primary_and_additional_in_one_request` (Task 3).
5. **The REST batch endpoint** (`/customers/batch`) may skip argument validation. Invalid IDs must still write nothing for groups. Pinned by `test_update_callback_revalidates_and_writes_nothing` (Task 3). Also, by hand: read WooCommerce's customer controller and record in the commit message whether a `WP_Error` from `update_additional_fields_for_object()` reaches the batch response.

---

## File Structure

| File | Status | Responsibility |
|---|---|---|
| `includes/wcb2b-customer-groups.php` | Create | Helpers: group check, priority, read/write additional groups, resolve, remove group from customers |
| `includes/wcb2b-functions.php` | Modify | `wcb2b_get_customer_group()` calls the resolver |
| `includes/classes/class-wcb2b.php` | Modify | Include the new file; bump version |
| `includes/views/html-admin-user.php` | Modify | "Additional groups" multi-select + "Active group" line |
| `includes/classes/class-wcb2b-admin-users.php` | Modify | Save additional groups; list column; group filter |
| `includes/classes/class-wcb2b-post_types.php` | Modify | Priority metabox and column; cleanup on trash |
| `includes/classes/class-wcb2b-shortcodes.php`, `includes/wcb2b-pluggable-functions.php` | Modify | T&C shortcode and RRP use the resolved group |
| `includes/classes/class-wcb2b-rest_api.php` | Modify | Customer group fields: read, write, validate, schema |
| `includes/legacy/api/class-wcb2b-api-groups.php` | Modify | `priority` on groups |
| `includes/classes/class-wcb2b-install.php`, `includes/wcb2b-update-functions.php` | Modify | 4.3.0 migration of the snippet's data |
| `includes/wcb2b-uninstall.php`, `includes/classes/class-wcb2b-hooks.php`, `woocommerce-b2b.php` | Modify | Uninstall key, protected meta, version |
| `tests/stubs/WP_User.php`, `WP_Error.php`, `WP_REST_Controller.php`, `WP_REST_Response.php` | Create | Minimal fakes for unit tests |
| `tests/Unit/CustomerGroupsTest.php`, `RestCustomerGroupsTest.php`, `RestGroupPriorityTest.php`, `MigrationTest.php` | Create | Tests |

---

### Task 1: Additional-groups helpers and resolution

**Files:**
- Create: `includes/wcb2b-customer-groups.php`, `tests/stubs/WP_User.php`, `tests/Unit/CustomerGroupsTest.php`
- Modify: `includes/wcb2b-functions.php:33-58` (`wcb2b_get_customer_group`), `includes/classes/class-wcb2b.php:99` (include the new file right after `wcb2b-functions.php`)

**Interfaces:**
- Produces (all in `includes/wcb2b-customer-groups.php`, plain functions each wrapped in `if ( ! function_exists() )`, as `wcb2b-uninstall.php` does):
  - `wcb2b_is_group( $group_id ): bool`: `$group_id` > 0 and `get_post_type()` is `'wcb2b_group'`.
  - `wcb2b_get_group_priority( $group_id ): int`: `(int) get_post_field( 'menu_order', $group_id )`.
  - `wcb2b_get_additional_groups( $user_id ): int[]`: the stored rows that pass `wcb2b_is_group()`, as unique ints in stored order.
  - `wcb2b_set_additional_groups( $user_id, array $group_ids ): int[]`: normalizes the IDs (int, `wcb2b_is_group`, unique, minus `(int) get_user_meta( $user_id, 'wcb2b_group', true )`), deletes all rows, adds one row per ID, and returns what it stored.
  - `wcb2b_resolve_group( array $candidate_ids, $user_id ): int`: highest priority wins, the lowest ID breaks ties, and the `wcb2b_resolve_customer_group` filter runs when there is more than one candidate.
  - `wcb2b_remove_group_from_customers( $group_id ): bool`: `delete_metadata( 'user', 0, 'wcb2b_additional_groups', (int) $group_id, true )`.
- Stub: `WP_User` with `public static $roles_by_id = array()` and a constructor that sets `$this->roles = self::$roles_by_id[ $id ] ?? array()`.

- [ ] **Step 1: Branch and commit the docs**

```bash
git checkout -b feature/multiple-customer-groups
git add docs/superpowers/specs/2026-12-22-multiple-customer-groups-design.md docs/superpowers/plans/2026-12-22-multiple-customer-groups.md
git commit -m "docs: design and plan for multiple customer groups"
```

- [ ] **Step 2: Add the `WP_User` stub, run `composer dump-autoload`, and write the failing tests**

`CustomerGroupsTest extends WCB2B_TestCase` with `@runTestsInSeparateProcesses` and `@preserveGlobalState disabled`.

`setUp()`:
- Require `includes/wcb2b-functions.php` and `includes/wcb2b-customer-groups.php`.
- Fixture `$this->groups = array( 10 => 0, 20 => 5, 30 => 5, 40 => 1, 99 => 0 )` (ID => menu_order; 99 is the guest group).
- Fixture `$this->user_meta = array()` (user ID => key => single value, or a list for `wcb2b_additional_groups`).
- Stub `get_post_type` and `get_post_status`: `'wcb2b_group'` / `'publish'` for fixture IDs, `false` otherwise.
- Stub `get_post_field` to read `menu_order` from the fixture.
- Stub `get_the_author_meta`, `get_user_meta`, `add_user_meta` and `delete_user_meta` against `$this->user_meta`.
- Stub `get_current_user_id` → `7`.
- `$this->options['wcb2b_guest_group'] = '99'`.
- `WP_User::$roles_by_id = array( 7 => array( 'customer' ), 8 => array( 'shop_manager' ) )`.

| Test | Arrange | Assert |
|---|---|---|
| `test_no_additional_groups_returns_primary_unchanged` | primary `'10'`, no additional | `assertSame( '10', wcb2b_get_customer_group( 7 ) )` (string, as today) |
| `test_no_groups_returns_guest_group` | none | `assertSame( '99', wcb2b_get_customer_group( 7 ) )` |
| `test_non_customer_role_ignores_additional_groups` | user 8, additional `array( 20 )` | `assertFalse( wcb2b_get_customer_group( 8 ) )` |
| `test_highest_priority_wins` | primary `'10'`, additional `array( 40 )` | `assertSame( 40, wcb2b_get_customer_group( 7 ) )` |
| `test_tie_goes_to_lowest_id` | primary `'30'`, additional `array( 20 )` | `assertSame( 20, ... )` |
| `test_deleted_primary_falls_through_to_additional` | primary `'55'` (not a group), additional `array( 10 )` | `assertSame( 10, ... )` |
| `test_nonexistent_additional_group_is_ignored` | primary `'10'`, additional rows `array( 77 )` | `assertSame( '10', ... )` and `assertSame( array(), wcb2b_get_additional_groups( 7 ) )` |
| `test_original_flag_returns_resolved_group_without_filter` | primary `'10'`, additional `array( 40 )`; `Filters\expectApplied( 'wcb2b_get_customer_group' )->never()` | `assertSame( 40, wcb2b_get_customer_group( 7, true ) )` |
| `test_resolve_filter_can_override` | primary `'10'`, additional `array( 40 )`; `Filters\expectApplied( 'wcb2b_resolve_customer_group' )->once()->with( 40, array( 10, 40 ), 7 )->andReturn( 10 )` | `assertSame( 10, ... )` |
| `test_resolve_filter_skipped_for_single_candidate` | `Filters\expectApplied( 'wcb2b_resolve_customer_group' )->never()` | `assertSame( 20, wcb2b_resolve_group( array( 20 ), 7 ) )` |
| `test_set_additional_groups_normalizes_input` | primary `'10'` | `assertSame( array( 20, 40 ), wcb2b_set_additional_groups( 7, array( '20', 20, '10', 40, 'x', 55 ) ) )`; stored rows equal `array( 20, 40 )` |
| `test_set_additional_groups_empty_clears` | rows `array( 20 )` | returns `array()`; no rows left |
| `test_remove_group_from_customers` | `Functions\expect( 'delete_metadata' )->once()->with( 'user', 0, 'wcb2b_additional_groups', 20, true )->andReturn( true )` | `assertTrue( wcb2b_remove_group_from_customers( 20 ) )` |

- [ ] **Step 3: Run the tests and confirm they fail**

Run: `vendor/bin/phpunit tests/Unit/CustomerGroupsTest.php`
Expected: FAIL, with an error that `includes/wcb2b-customer-groups.php` is missing (failed opening required file).

- [ ] **Step 4: Implement the helpers in `includes/wcb2b-customer-groups.php`**

Use `@version 4.3.0`. `wcb2b_resolve_group()` sorts with `usort` on `( priority DESC, id ASC )` over `array_values( array_unique( array_map( 'intval', $candidate_ids ) ) )`.

- [ ] **Step 5: Change the customer branch of `wcb2b_get_customer_group()`**

The rest of the function stays unchanged:

```php
} else {
    $primary_id = false;
    if ( $user_group_id = get_the_author_meta( 'wcb2b_group', $user_id ) ) {
        if ( false !== get_post_status( $user_group_id ) ) {
            $group_id = $primary_id = $user_group_id;
        }
    }
    // Several groups: the highest priority wins
    if ( $additional = wcb2b_get_additional_groups( $user_id ) ) {
        $group_id = wcb2b_resolve_group( array_merge( $primary_id ? array( (int) $primary_id ) : array(), $additional ), $user_id );
    }
}
```

Add the `include_once WCB2B_ABSPATH . 'includes/wcb2b-customer-groups.php';` line in `WooCommerceB2B::includes()`.

- [ ] **Step 6: Run the full suite**

Run: `vendor/bin/phpunit`
Expected: all tests pass (31 existing + 13 new).

- [ ] **Step 7: Commit**

```bash
git add includes/wcb2b-customer-groups.php includes/wcb2b-functions.php includes/classes/class-wcb2b.php tests/stubs/WP_User.php tests/Unit/CustomerGroupsTest.php
git commit -m "feat: resolve a customer's group from primary and additional groups by priority"
```

---

### Task 2: Admin screens and resolved-group readers

**Files:**
- Modify: `includes/views/html-admin-user.php:24-41`, `includes/classes/class-wcb2b-admin-users.php` (`user_profile_update` :59, `render_columns_value` :112, `query_filters` :233), `includes/classes/class-wcb2b-post_types.php` (`add_metabox` :109, `render_columns` :1468, `render_columns_value` :1513, `make_columns_sortable` :1765, `deleted_group` :2519), `includes/classes/class-wcb2b-shortcodes.php:46`, `includes/wcb2b-pluggable-functions.php:269,296`

**Interfaces:**
- Consumes (Task 1): `wcb2b_get_additional_groups()`, `wcb2b_set_additional_groups()`, `wcb2b_remove_group_from_customers()`, `wcb2b_get_customer_group()`, `wcb2b_get_group_priority()`.

These are view and hook wiring with no unit seam. The tested logic is in Task 1. Verify by linting, running the suite, and checking by hand on a dev site.

- [ ] **Step 1: User profile view**

Below the existing Group `<tr>` in the "User group" table, add two rows.

"Additional groups" row:
- A `<select name="wcb2b_additional_groups[]" id="wcb2b_additional_groups" multiple size="6" class="regular-text">` listing `wcb2b_get_groups()`, without the current primary.
- Options from `wcb2b_get_additional_groups( $user->ID )` are pre-selected.
- Help text (`wcb2b-help`): "Hold Ctrl/Cmd to select several. When a customer belongs to several groups, the group with the highest priority applies."

"Active group" row:
- Read-only.
- Shows `get_the_title()` of `wcb2b_get_customer_group( $user->ID, true )`, or `-- None --` when it is false.

- [ ] **Step 2: Save in `WCB2B_Admin_Users::user_profile_update()`**

Right after the `update_user_meta( $user_id, 'wcb2b_group', ... )` line, add:

```php
wcb2b_set_additional_groups( $user_id, isset( $_POST['wcb2b_additional_groups'] ) ? (array) wp_unslash( $_POST['wcb2b_additional_groups'] ) : array() );
```

- [ ] **Step 3: Users list Group column and filter**

`render_columns_value`, `wcb2b_group` column:
- Return the primary group's title as today.
- When the customer has additional groups, append `'<br><small>+ ' . esc_html( implode( ', ', titles ) ) . '</small>'`.

`query_filters`: the `wcb2b_group_search` clause becomes:

```php
array( 'relation' => 'OR',
    array( 'key' => 'wcb2b_group', 'value' => $id ),
    array( 'key' => 'wcb2b_additional_groups', 'value' => $id ) )
```

Wrap it in one extra array, as the existing status clause is.

- [ ] **Step 4: Group priority field, column and trash cleanup in `WCB2B_Post_Types`**

Priority metabox:
- In `add_metabox()`, add `add_meta_box( 'wcb2b_group-priority-meta_box', __( 'Priority', 'woocommerce-b2b' ), $callback, null, 'side' )`.
- `$callback` renders `<input type="number" step="1" name="menu_order" value="<?php echo (int) $post->menu_order; ?>">` and the help text "Higher numbers win when a customer belongs to several groups."
- WordPress saves the `menu_order` field on post save by itself, so don't add save code.

Groups list column:
- `render_columns`: add `'wcb2b_group_priority' => __( 'Priority', 'woocommerce-b2b' )` right after the title column.
- `render_columns_value`: show `wcb2b_get_group_priority( $post_id )`.
- `make_columns_sortable`: `'wcb2b_group_priority' => 'menu_order'`.

Trash cleanup:
- At the end of `deleted_group()`, call `wcb2b_remove_group_from_customers( $post_id );`.

- [ ] **Step 5: Use the resolved group in the shortcode and RRP**

In `terms_conditions_shortcode()`, `wcb2b_display_rrp()` and `wcb2b_display_variation_rrp()`, replace `get_the_author_meta( 'wcb2b_group', get_current_user_id() )` with `wcb2b_get_customer_group()`.

- [ ] **Step 6: Lint and run the suite**

Run: `for f in includes/views/html-admin-user.php includes/classes/class-wcb2b-admin-users.php includes/classes/class-wcb2b-post_types.php includes/classes/class-wcb2b-shortcodes.php includes/wcb2b-pluggable-functions.php; do php -l "$f"; done && vendor/bin/phpunit`
Expected: `No syntax errors detected` for each file, and all tests pass.

- [ ] **Step 7: Check by hand on a dev site (if one is available)**

1. On a customer's profile, choose two additional groups and save. Both stay selected, and "Active group" shows the one with the higher priority.
2. Set a group's priority to 3 on its edit screen. The Groups list shows 3 and sorts by priority.
3. Filter the Users list by an additional group. The customer appears.
4. Trash that group. It's gone from the customer's additional groups.

Record in the commit message which of these checks you ran.

- [ ] **Step 8: Commit**

```bash
git add includes/views/html-admin-user.php includes/classes/class-wcb2b-admin-users.php includes/classes/class-wcb2b-post_types.php includes/classes/class-wcb2b-shortcodes.php includes/wcb2b-pluggable-functions.php
git commit -m "feat: manage additional customer groups and group priority in admin"
```

---

### Task 3: REST API

**Files:**
- Create: `tests/stubs/WP_Error.php`, `tests/stubs/WP_REST_Controller.php`, `tests/stubs/WP_REST_Response.php`, `tests/Unit/RestCustomerGroupsTest.php`, `tests/Unit/RestGroupPriorityTest.php`
- Modify: `includes/classes/class-wcb2b-rest_api.php` (`init_hooks` :26, `add_customer_meta` :91), `includes/legacy/api/class-wcb2b-api-groups.php` (`create_item`, `update_item`, `prepare_item_for_response`, `prepare_item_for_database`)

**Interfaces:**
- Consumes (Task 1): `wcb2b_is_group()`, `wcb2b_get_group_priority()`, `wcb2b_get_additional_groups()`, `wcb2b_set_additional_groups()`, `wcb2b_get_customer_group()`. Also `wcb2b_has_role()`, which already exists.
- Produces (public methods on `WCB2B_Rest_Controller`):
  - `register_customer_group_fields(): void`, hooked `add_action( 'rest_api_init', ..., 5 )` so that it runs before WooCommerce builds its route args at priority 10. It calls `register_rest_field( 'customer', ... )` three times, in this order:
    - `'wcb2b_group'`: `update_callback` `update_customer_group`; schema `type` `array( 'integer', 'object', 'array' )`; `arg_options.validate_callback` `validate_customer_group`.
    - `'wcb2b_additional_groups'`: `update_callback` `update_customer_additional_groups`; schema `type` `'array'`, `items.type` `'integer'`; `arg_options.validate_callback` `validate_customer_additional_groups`.
    - `'wcb2b_active_group'`: schema only, `readonly` `true`.

    None of them has a `get_callback`. Reads stay in `add_customer_meta()`.
  - `validate_customer_group( $value, $request, $param ): true|WP_Error`: accepts `0` or an ID that passes `wcb2b_is_group()`.
  - `validate_customer_additional_groups( $value, $request, $param ): true|WP_Error`: accepts an array whose every item passes `wcb2b_is_group()`.
  - `update_customer_group( $value, $user ): true|WP_Error` and `update_customer_additional_groups( $value, $user ): true|WP_Error`, where `$user` is a `WP_User`.
    - Each returns `wcb2b_rest_not_customer` when `! wcb2b_has_role( $user->ID, 'customer' )`.
    - Each validates again with its validator (the batch path may skip validation) and writes nothing on error.
    - `update_customer_group` writes `update_user_meta( $user->ID, 'wcb2b_group', (int) $value )`, then calls `wcb2b_set_additional_groups( $user->ID, wcb2b_get_additional_groups( $user->ID ) )` to strip a now-primary ID.
- Response shape: `wcb2b_additional_groups` = `array( array( 'id', 'name', 'discount', 'priority' ), ... )`, sorted by priority DESC, then ID ASC. `wcb2b_active_group` = `array( 'id', 'name', 'discount' )` for `wcb2b_get_customer_group( $customer->ID )`, or `array()` when it is false. Build both with a private `group_summary( $group_id ): array` that also replaces the existing inline `wcb2b_group` build. Its output stays `{ id, name, discount }` or `array()`.
- Stubs: `WP_Error( $code, $message, $data )` with `get_error_code()` and `get_error_data()`; an empty `WP_REST_Controller`; `WP_REST_Response( $data, $status )` with a public `$data`.

- [ ] **Step 1: Add the stubs, run `composer dump-autoload`, and write the failing customer tests**

`RestCustomerGroupsTest`:
- Uses the same group and user-meta fixtures as Task 1. Copy the setUp stubs; don't share them through a base class, because this is a second user only.
- Also stubs `get_post`, `get_post_meta`, `update_user_meta` and `register_rest_field`.
- Requires `class-wcb2b-rest_api.php` and takes the returned instance.

| Test | Assert |
|---|---|
| `test_registers_three_customer_fields_before_wc_routes` | `Functions\expect( 'register_rest_field' )->times( 3 )`; fields in order `wcb2b_group`, `wcb2b_additional_groups`, `wcb2b_active_group`; `has_action( 'rest_api_init', array( $controller, 'register_customer_group_fields' ) ) === 5` |
| `test_validate_rejects_unknown_group` | `validate_customer_additional_groups( array( 20, 55 ), null, 'wcb2b_additional_groups' )` is a `WP_Error` with code `wcb2b_rest_invalid_group` and `get_error_data()['status'] === 400` |
| `test_validate_accepts_zero_primary` | `validate_customer_group( 0, null, 'wcb2b_group' ) === true` |
| `test_update_callback_revalidates_and_writes_nothing` | `update_customer_additional_groups( array( 55 ), new WP_User( 7 ) )` is a `WP_Error`; `add_user_meta` and `delete_user_meta` never called |
| `test_update_refuses_non_customer` | `update_customer_group( 10, new WP_User( 8 ) )` returns a `WP_Error` with code `wcb2b_rest_not_customer` |
| `test_rest_primary_and_additional_in_one_request` | rows `array( 20 )`; `update_customer_group( 40, $u )` then `update_customer_additional_groups( array( 40, 20 ), $u )` → stored primary `40`, rows `array( 20 )` |
| `test_customer_response_lists_groups` | primary `'10'`, rows `array( 30, 20 )`; `add_customer_meta()` → `wcb2b_group['id'] === 10`, `array_column( wcb2b_additional_groups, 'id' ) === array( 20, 30 )`, `wcb2b_additional_groups[0]['priority'] === 5`, `wcb2b_active_group['id'] === 20` |
| `test_customer_response_without_groups_keeps_shape` | no meta → `wcb2b_group === array()`, `wcb2b_additional_groups === array()`, `wcb2b_active_group['id'] === 99` (guest) |

- [ ] **Step 2: Write the failing groups tests**

`RestGroupPriorityTest` requires `includes/legacy/api/class-wcb2b-api-groups.php`.

| Test | Assert |
|---|---|
| `test_group_response_has_priority` | a group post with `menu_order` 4 → `prepare_item_for_response()` returns an object with `priority === 4` |
| `test_create_passes_priority` | `Functions\expect( 'wp_insert_post' )->once()->with( Mockery::on( fn( $a ) => 3 === $a['menu_order'] ) )` for `create_item( array( 'name' => 'Gold', 'priority' => '3' ) )` (stub `get_page_by_title` → null; `get_post` and `get_post_meta` for the follow-up `get_item()`) |
| `test_update_sets_priority` | `Functions\expect( 'wp_update_post' )->once()->with( array( 'ID' => 5, 'menu_order' => 2 ) )` for `update_item( array( 'id' => 5, 'priority' => 2 ) )` |

- [ ] **Step 3: Run the tests and confirm they fail**

Run: `vendor/bin/phpunit tests/Unit/RestCustomerGroupsTest.php tests/Unit/RestGroupPriorityTest.php`
Expected: FAIL. The test reports that `register_customer_group_fields` and the other new methods don't exist, and `priority` is missing from the group response.

- [ ] **Step 4: Implement the customer fields and the `group_summary()` refactor in `class-wcb2b-rest_api.php`**

Error messages:
- `__( 'Invalid group ID: %s', 'woocommerce-b2b' )`, filled with the offending IDs joined by ", ".
- `__( 'Groups can only be set on customers', 'woocommerce-b2b' )`.

- [ ] **Step 5: Implement `priority` in the groups controller**

- `prepare_item_for_response` sets `$group->priority = (int) $group->menu_order;`.
- `prepare_item_for_database` adds `'menu_order' => (int) $request['priority']` when it is set.
- `update_item` replaces its name-only `wp_update_post` with one call that carries `ID` plus `post_title` and/or `menu_order` for whichever is present. It skips the call when neither is present.

- [ ] **Step 6: Run the full suite**

Run: `vendor/bin/phpunit`
Expected: all tests pass.

- [ ] **Step 7: Check the batch behaviour (Review Focus 5) and commit**

Read `WC_REST_Customers_V1_Controller::update_item()` (WooCommerce `includes/rest-api/Controllers/Version1/`). Note whether it checks the return value of `update_additional_fields_for_object()`.

```bash
git add includes/classes/class-wcb2b-rest_api.php includes/legacy/api/class-wcb2b-api-groups.php tests/stubs tests/Unit/RestCustomerGroupsTest.php tests/Unit/RestGroupPriorityTest.php
git commit -m "feat: read and write customer groups and group priority over REST"
```

Put one line in the commit body: whether batch requests surface the group error.

---

### Task 4: Snippet migration, uninstall and version 4.3.0

**Files:**
- Create: `tests/Unit/MigrationTest.php`
- Modify: `includes/wcb2b-update-functions.php` (append), `includes/classes/class-wcb2b-install.php:67` (`$db_updates`), `includes/wcb2b-uninstall.php` (usermeta `IN` list), `includes/classes/class-wcb2b-hooks.php:119` (`hide_protected_meta` list), `woocommerce-b2b.php` (header `Version`), `includes/classes/class-wcb2b.php` (`$version`), `tests/Unit/UninstallTest.php`

**Interfaces:**
- Consumes (Task 1): `wcb2b_is_group()`, `wcb2b_get_additional_groups()`, `wcb2b_set_additional_groups()`.
- Produces: `wcb2b_migrate_additional_groups_430(): bool`. It is registered as `'4.3.0' => array( 'wcb2b_migrate_additional_groups_430' )` and always returns `true`.
  - For each user from `get_users( array( 'meta_key' => '_wcb2b_mg_groups', 'fields' => 'ID' ) )`, call `wcb2b_set_additional_groups( $id, array_merge( wcb2b_get_additional_groups( $id ), (array) get_user_meta( $id, '_wcb2b_mg_groups', true ) ) )`.
  - Take the valid groups in `(array) get_option( '_wcb2b_mg_priority', array() )`, in list order, and count them as n. Give each `wp_update_post( array( 'ID' => $id, 'menu_order' => n - index ) )`.
  - Never delete `_wcb2b_mg_*` data.

- [ ] **Step 1: Write the failing tests**

`MigrationTest`:
- Uses the Task 1 fixtures.
- Requires `wcb2b-customer-groups.php` and `wcb2b-update-functions.php`.
- Stubs `get_users` → `array( 7 )` and `wp_update_post`, which records `ID => menu_order`.

| Test | Assert |
|---|---|
| `test_copies_snippet_groups_without_primary` | primary `'10'`, `_wcb2b_mg_groups` = `array( 10, 20, 55 )` → rows `array( 20 )` |
| `test_second_run_adds_no_duplicates` | run twice → rows `array( 20 )` |
| `test_priority_list_becomes_menu_order` | option `_wcb2b_mg_priority` = `array( 30, 55, 10 )` → recorded `array( 30 => 2, 10 => 1 )` |
| `test_no_snippet_data_changes_nothing` | no users, no option → `wp_update_post` never called; returns `true` |

In `UninstallTest::test_package_uninstall_removes_options_and_meta`, add `assertStringContainsString( "'wcb2b_additional_groups'", $this->wpdb->queries[7] )`. That is the usermeta `IN` query, the 8th `$wpdb->query()` in `wcb2b_uninstall()`.

- [ ] **Step 2: Run the tests and confirm they fail**

Run: `vendor/bin/phpunit tests/Unit/MigrationTest.php tests/Unit/UninstallTest.php`
Expected: FAIL. `wcb2b_migrate_additional_groups_430()` is undefined, and the uninstall query has no `wcb2b_additional_groups`.

- [ ] **Step 3: Implement**

1. Add the migration function and its `$db_updates` entry.
2. Add `'wcb2b_additional_groups'` to the usermeta `IN ( ... )` list in `wcb2b_uninstall()`, and to the `hide_protected_meta()` list.
3. Bump `Version: 4.3.0` and `public $version = '4.3.0';`.
4. Update the `@version` docblocks of every file changed in Tasks 1–4 to 4.3.0.

- [ ] **Step 4: Run the full suite**

Run: `vendor/bin/phpunit`
Expected: all tests pass.

- [ ] **Step 5: Commit**

```bash
git add includes/wcb2b-update-functions.php includes/classes/class-wcb2b-install.php includes/wcb2b-uninstall.php includes/classes/class-wcb2b-hooks.php woocommerce-b2b.php includes tests/Unit/MigrationTest.php tests/Unit/UninstallTest.php
git commit -m "feat: migrate multi-group snippet data and bump to 4.3.0"
```
