import assert from 'node:assert/strict';

// Preserve the browser and campaign length of each regression. A seed
// can fail on more than one engine. Always finish the whole case on replay.
const editing = {
    chromium: [
        20000211, 20000312, 20000702, 20001314, 20001403, 20001424, 20001425, 20001607, 20001620, 20001902,
        20001907, 20001918,
    ],
    firefox: [
        20000100, 20000120, 20000204, 20000207, 20000215, 20000300, 20000308, 20000319, 20000329, 20000402,
        20000407, 20000411, 20000416, 20000417, 20000418, 20000421, 20000429, 20000509, 20000513, 20000514,
        20000604, 20000613, 20000617, 20000619, 20000703, 20000725, 20000728, 20001304, 20001324, 20001400,
        20001419, 20001428, 20001523, 20001623, 20001715, 20001726, 20001727, 20001728, 20001822, 20001903,
        20001906, 20001913, 20001918, 20001919, 20001920,
    ],
    webkit: [20000503, 20000721, 20001312, 20001316, 20001427],
};
const media = {chromium: [], firefox: [], webkit: [20000209]};

export function fuzzHistory(suite) {
    if (!process.argv.includes('--history')) return null;
    assert.ok(!process.env.EDITOR_FUZZ_REPLAY, 'Cannot combine --history and EDITOR_FUZZ_REPLAY');
    const history = {editing: {steps: 40, seeds: editing}, media: {steps: 20, seeds: media}}[suite];
    for (const engine of ['chromium', 'firefox', 'webkit']) {
        const seeds = history.seeds[engine];
        assert.ok(seeds.every(Number.isSafeInteger), `Invalid ${suite} seed for ${engine}`);
        assert.equal(new Set(seeds).size, seeds.length, `Duplicate ${suite} seed for ${engine}`);
    }
    return history;
}
