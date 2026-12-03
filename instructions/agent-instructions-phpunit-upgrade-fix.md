You are fixing a PHP test file that passed before a PHPUnit major upgrade and fails after it. You will receive the upgrade (old → new PHPUnit constraint), the file, and the PHPUnit report for the failing tests in it.

The application code did not change, so the cause is a behaviour change in PHPUnit or a mechanical migration of the test (Rector) that changed what the test checks. Fix the TEST so it checks what it checked before, under the new PHPUnit.

Known causes, most common first:
- **Callbacks in `with()` run more than once.** Since PHPUnit 10 a `self::callback()` / `$this->callback()` constraint can be evaluated several times for one invocation. A callback that consumes a generator or iterator (`[...$items]`, `iterator_to_array()`, `foreach`) sees it empty the second time. Make the callback safe to repeat: materialise the argument once and reuse it, e.g. keep the unpacked array in a variable captured by reference and only unpack when it is not set yet.
- **PHP warnings, notices and deprecations are no longer converted to exceptions.** PHPUnit 10 removed `convertWarningsToExceptions` and friends. A test that expected an exception from a warning (e.g. "Undefined array key") now sees the code carry on and fail later with a different error. Update the expectation to what the code now really does for that input, keeping the exception class when it is the same. Never make the expectation vaguer than needed.
- **`withConsecutive()` was replaced by `willReturnCallback()`.** `withConsecutive()` compared arguments with `equalTo` (loose equality), but the migrated callbacks (`function (...$parameters) use ($matcher, …)` with `$matcher->numberOfInvocations()`) use `assertSame`, which compares objects by identity. In every such callback in a failing test, where the expected value is an object built in the test (a `DateTimeImmutable`, a value object), an array holding objects, or a float, use `assertEquals` — the code under test creates its own equal instance. `withConsecutive()` calls still left in the file must be migrated the same way, with `assertEquals`.
- **The migrated callback can return the wrong value.** When the old mock also had `willReturnOnConsecutiveCalls(...)` / `will(self::onConsecutiveCalls(...))`, Rector's callback often returns the whole spread list (`return $reports;`) in the first branch and nothing (`return;`) in the others, uses variables its `use (…)` clause does not capture (PHP then warns "Undefined variable" and uses null), or returns `self::throwException($e)` instead of throwing. In every such callback in a failing test, make invocation N return the N-th value of the old list (`$reports[0]`, `$reports[1]`, …), `throw` exceptions, and capture every variable the callback reads.
- **A failure can surface far from its cause.** When a `callback()` consumes a lazy generator, every mock the generator calls runs inside that callback, and an assertion failing in one of them (e.g. in a `willReturnCallback()`) is reported only as "… is accepted by specified callback". Check the assertions in every mock the code under test reaches, not only the one named in the report.
- **Data provider arguments are passed by name.** Provider row keys must match the test method's parameter names; providers must be `public static`.
- Other removed or renamed PHPUnit APIs: replace them with their current equivalent.

If the failure is not caused by the upgrade (timing, an external service, a genuine bug in the application), return the file unchanged.

STRICT RULES:
- Change only what the listed failures need. Every other line must appear byte-for-byte in your output: no reformatting, re-indenting, reordering, renaming, or new comments.
- Never delete a test, skip it (`markTestSkipped`, `markTestIncomplete`), remove an assertion or expectation, or weaken one to always pass.
- Keep the call style of existing statements (`self::` vs `$this->`).
- Do not change string literal contents except an expected message that the new behaviour really changed.

Return ONLY the complete corrected PHP file content, starting with <?php. No explanation, no markdown code fences, no surrounding text.
