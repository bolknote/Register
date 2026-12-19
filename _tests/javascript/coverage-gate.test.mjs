import test from 'node:test';
import assert from 'node:assert/strict';
import {spawnSync} from 'node:child_process';
import {mkdtempSync, rmSync, writeFileSync} from 'node:fs';
import {tmpdir} from 'node:os';
import {join} from 'node:path';
import {fileURLToPath} from 'node:url';

const checker = fileURLToPath(new URL('../../tools/quality/check-coverage.php', import.meta.url));

test('Clover gate enforces both the fixed minimum and the unrounded change from the base', t => {
    const directory = mkdtempSync(join(tmpdir(), 'register-coverage-'));
    t.after(() => rmSync(directory, {recursive: true, force: true}));
    function check(covered, base, total = 100000) {
        const reports = [covered, base].filter(value => value !== undefined).map((count, i) => {
            const path = join(directory, i + '.xml');
            writeFileSync(path, '<coverage><project><metrics statements="' + total
                + '" coveredstatements="' + count + '"/></project></coverage>');
            return path;
        });
        const result = spawnSync(process.env.PHP_BIN || 'php', [checker, ...reports],
            {env: {...process.env, GITHUB_STEP_SUMMARY: ''}, encoding: 'utf8'});
        assert.ifError(result.error);
        assert.equal(result.signal, null);
        return result.status;
    }

    assert.equal(check(80000), 0);
    assert.equal(check(79999, 79000), 1);
    assert.equal(check(81800, 81900), 0);
    assert.equal(check(81799, 81900), 1);
    assert.equal(check(82500, 81900), 0);
    assert.notEqual(check(0, undefined, 0), 0);
    assert.notEqual(check(82500, 'bad'), 0);
    assert.notEqual(check(100001), 0);
});
