# Login Test Report

Generated: 2026-09-10T04:57:03.585Z
Overall result: **FAILED**

- Passed: 50
- Failed: 1
- Skipped: 9

## Test environment variables

The skipped account cases (TC-038 / TC-039) need credentials supplied through the environment. Set these in `.env` (placeholders are in `.env.example`) before running the suite or `php artisan test tests/Feature/LoginTest.php`:

| Variable | Used by | Value to set |
|---|---|---|
| `LOGIN_TEST_LOCKED_EMAIL` | TC-038 | Any email, e.g. `locked@demo.test` |
| `LOGIN_TEST_LOCKED_PASSWORD` | TC-038 | A **wrong** password, e.g. `wrong-password` — the test fails it 5 times to trigger the lockout, then expects "Too many sign-in attempts. This account is temporarily locked…" |
| `LOGIN_TEST_INACTIVE_EMAIL` | TC-039 | Email of a user whose **Active** switch is off (Settings › Users) |
| `LOGIN_TEST_INACTIVE_PASSWORD` | TC-039 | That user's real password — the test expects "This account has been disabled." |

Lockout is per email + IP: 5 failed attempts, 60-second cooldown, cleared by a successful sign-in.

## Results

| TC ID | Test Case | Status | Notes |
|---|---|---|---|
| CAT-001 | New item Save is disabled until Name is filled | ✅ PASS |  |
| CAT-002 | SKU auto-derives from Name | ✅ PASS |  |
| CAT-003 | Create, verify, and delete a menu item (no price required) | ✅ PASS |  |
| CAT-010 | New category Save is disabled until Name is filled | ✅ PASS |  |
| CAT-011 | Create, verify, and delete a category | ✅ PASS |  |
| CAT-020 | New item Save is disabled until Name AND Unit are set | ✅ PASS |  |
| CAT-021 | Negative opening stock is clamped to 0 on save (not rejected, not stored negative) | ✅ PASS |  |
| CAT-030 | Recipe requires a Menu Item + Variant; can save with zero ingredients (flagged "Not costed") | ✅ PASS |  |
| TC-001 | Login with valid credentials redirects to expected page | ✅ PASS |  |
| TC-002 | Login with invalid username shows error | ✅ PASS |  |
| TC-003 | Login with invalid password shows error | ✅ PASS |  |
| TC-004 | Login with both invalid credentials shows error | ✅ PASS |  |
| TC-005 | Username field blank shows required validation | ✅ PASS |  |
| TC-006 | Password field blank shows required validation | ✅ PASS |  |
| TC-007 | Both fields blank shows required validation | ✅ PASS |  |
| TC-008 | Password is masked by default | ✅ PASS |  |
| TC-011 | Valid email format is accepted (no client-side error) | ✅ PASS |  |
| TC-012 | Invalid email format ("test@") is rejected client-side | ✅ PASS |  |
| TC-013 | Email without @ is rejected client-side | ✅ PASS |  |
| TC-014 | Email without domain is rejected client-side | ✅ PASS |  |
| TC-015 | Username with leading spaces | ✅ PASS |  |
| TC-016 | Username with trailing spaces | ✅ PASS |  |
| TC-017 | Password with internal spaces is submitted as-is | ✅ PASS |  |
| TC-018 | Minimum-length email (short local part) accepted client-side | ✅ PASS |  |
| TC-019 | Long email local part accepted client-side (no maxlength set) | ✅ PASS |  |
| TC-020 | Very long email does not crash the form | ✅ PASS |  |
| TC-021 | Minimum-length password (1 char) is submitted, not blocked client-side | ✅ PASS |  |
| TC-022 | Long password (100 chars) is submitted, not blocked client-side | ✅ PASS |  |
| TC-023 | Very long password does not crash the form | ✅ PASS |  |
| TC-024 | Special characters in username | ✅ PASS |  |
| TC-025 | Special characters in password are accepted | ✅ PASS |  |
| TC-026 | Numeric-only username is rejected client-side (not a valid email) | ✅ PASS |  |
| TC-027 | Numeric-only password is submitted as-is | ✅ PASS |  |
| TC-028 | Password set via fill (paste-equivalent) is accepted | ✅ PASS |  |
| TC-029 | Clearing username field empties it and re-triggers required validation | ✅ PASS |  |
| TC-030 | Clearing password field empties it and re-triggers required validation | ✅ PASS |  |
| TC-031 | Login using Enter key submits the form | ✅ PASS |  |
| TC-032 | Login button is not disabled when fields are empty | ✅ PASS |  |
| TC-040 | Multiple failed attempts — check for rate limiting/lockout | ✅ PASS | No visible rate limiting/lockout after 6 rapid failed attempts — recommend verifying server-side throttling exists. |
| TC-041 | SQL injection payload does not bypass authentication | ✅ PASS |  |
| TC-042 | XSS payload is not executed | ✅ PASS |  |
| TC-043 | Login page is served over HTTPS | ✅ PASS |  |
| TC-044 | Password is never exposed in the URL | ✅ PASS |  |
| TC-045 | Password value never appears in page HTML source | ✅ PASS |  |
| TC-046 | Successful login redirects to the correct page | ✅ PASS |  |
| TC-047 | Logout after successful login | ✅ PASS |  |
| TC-048 | Protected page is not accessible after logout | ✅ PASS |  |
| TC-050 | Login page is usable at mobile size (390x844) | ✅ PASS |  |
| TC-050 | Login page is usable at tablet size (768x1024) | ✅ PASS |  |
| TC-050 | Login page is usable at desktop size (1440x900) | ✅ PASS |  |
| TC-033 | Double-clicking Login does not fire duplicate requests | ❌ FAIL | Error: expect(received).toBeLessThanOrEqual(expected) |
| TC-009 | Show password toggle | ⚪ SKIP | No show-password toggle exists on this login page |
| TC-010 | Hide password toggle | ⚪ SKIP | No hide-password toggle exists on this login page |
| TC-035 | Forgot Password with registered email | ⚪ SKIP | No password-recovery flow exists on this login page |
| TC-036 | Remember Me checked | ⚪ SKIP | No Remember Me checkbox exists on this login page |
| TC-037 | Remember Me unchecked | ⚪ SKIP | No Remember Me checkbox exists on this login page |
| TC-038 | Account locked shows appropriate message | ⚪ SKIP | No locked test account provided (set LOGIN_TEST_LOCKED_EMAIL / LOGIN_TEST_LOCKED_PASSWORD) |
| TC-039 | Inactive account login is prevented | ⚪ SKIP | No inactive test account provided (set LOGIN_TEST_INACTIVE_EMAIL / LOGIN_TEST_INACTIVE_PASSWORD) |
| TC-034 | Forgot Password link | ⚪ SKIP | No Forgot Password link exists on this login page |
| TC-049 | Session timeout after inactivity | ⚪ SKIP | Requires waiting out a real session-timeout window — not practical for an automated run; verify manually |

## Findings worth reviewing

- **TC-040** (Multiple failed attempts — check for rate limiting/lockout): No visible rate limiting/lockout after 6 rapid failed attempts — recommend verifying server-side throttling exists.

## Screenshots

### responsive-desktop.png
![responsive-desktop.png](test-artifacts/responsive-desktop.png)

### responsive-mobile.png
![responsive-mobile.png](test-artifacts/responsive-mobile.png)

### responsive-tablet.png
![responsive-tablet.png](test-artifacts/responsive-tablet.png)
