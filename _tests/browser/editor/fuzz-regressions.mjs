import assert from 'node:assert/strict';
import {mkdir, readFile} from 'node:fs/promises';
import {pathToFileURL} from 'node:url';
import {chromium, firefox, webkit} from 'playwright';
import {createFixtureServer} from './server.mjs';
import {applyFuzzAction, openFuzzEditor, fuzzSnapshot, historyRoundTrip, saveRoundTrip, timed} from './fuzz-editing.mjs';
import {applyMediaFuzzAction, mediaState} from './fuzz-media-state.mjs';
import {fulfillPreview} from './html-block-tests.mjs';
import {formData} from './save-tests.mjs';

const corpus = [
    'delete-list-item-removes-following-paragraph',
    'code-freezes-after-caption',
    'list-detaches-image-caption',
    'paragraph-duplicates-tables',
    'drag-into-nested-caption-loses-image',
    'html-redo-select-all-escapes-editor',
    'caption-redo-moves-typing-to-end',
    'caption-cancel-backspace-navigates-away',
];

export async function runFuzzRegressions(browser, origin) {
    await mkdir(new URL('../../_output/editor-fuzz/', import.meta.url), {recursive: true});
    const tests = [];
    for (const name of corpus) {
        const test = JSON.parse(await readFile(new URL(`./fuzz-corpus/${name}.json`, import.meta.url), 'utf8'));
        tests.push({name, test});
    }
    const deletion = structuredClone(tests[0].test);
    deletion.operations[0].kind = 'backspace';
    tests.push({name: 'backspace-list-boundary', test: deletion});
    const picture = (name) => '<div class="post-picture post-media-picture"><img src="/responsive-image.svg"'
        + ' width="160" height="90" alt="' + name + '"><div class="post-caption">Caption ' + name + '</div></div>';
    const nested = '<blockquote><p>Before</p>' + picture('A') + '<p>After</p></blockquote>'
        + '<ul><li>List item' + picture('B') + '</li></ul>';
    for (const index of [1, 2]) {
        const test = structuredClone(tests[index].test);
        test.initial = nested;
        if (index === 2) test.operations[0].format = 'ordered-list';
        tests.push({name: index === 1 ? 'code-with-nested-attachments' : 'ordered-list-with-nested-attachments', test});
    }
    const table = structuredClone(tests[3].test);
    table.initial = table.initial.replace('<p>Cell A</p>', '<h2>Cell A</h2>').replace('<p>Cell D</p>', '<h3>Cell D</h3>');
    table.operations[0].start.selector = 'table:first-of-type td:first-child h2';
    table.operations[0].start.offset = 0;
    table.operations[0].end.selector = 'table:last-of-type td:last-child h3';
    tests.push({name: 'paragraph-converts-headings-without-duplicating-tables', test: table});
    const drag = structuredClone(tests[4].test);
    drag.html = '<blockquote>' + picture('A') + '</blockquote><ul><li>' + picture('B') + '</li></ul><p>After</p>';
    tests.push({name: 'drag-into-list-caption', test: drag});

    // Reduced cases from seeded runs. Explicit endpoints are stable
    // across browsers even when native editing splits text nodes differently.
    const add = (name, initial, operations, check) => tests.push({
        name, test: {initial, operations: [operations].flat().map(op => ({a: 0, b: 1, ...op}))}, check,
    });
    const all = format => ({kind: 'format', format, nativeSelectAll: true});
    const point = (selector, offset) => ({selector, offset});
    add('replace-deep-list-through-parent-text',
        '<p>TOP</p><ul><li><ul><li><ul><li>AB</li></ul></li></ul><strong>EF</strong></li></ul>', [
            {kind: 'type', text: 'X', start: point('li li li', 0), end: point('strong', 0), backwards: true},
            {kind: 'type', text: 'Y', keepSelection: true},
        ], async body => {
            assert.equal(await body.textContent(), 'TOPXYEF');
            assert.equal(await body.locator('strong').textContent(), 'EF');
        });
    add('replace-deep-list-before-bare-text',
        '<p>TOP</p><ul><li><ul><li><ul><li>AB</li></ul></li></ul>EF</li></ul>',
        {kind: 'type', text: 'x', a: 0.4, b: 0.9, edge: 'start'},
        async body => assert.equal(await body.textContent(), 'TOPxEF'));
    // Continue typing to check the insertion point as well as the text
    // outside the original selection.
    const continueTyping = {kind: 'type', text: 'Y', keepSelection: true};
    add('backspace-between-paragraph-and-parent',
        '<ul><li><p>AB</p></li></ul>', [
            {kind: 'backspace', start: point('p', 2), end: {...point('li', 1), element: true}, backwards: true},
            continueTyping,
        ], async body => assert.equal(await body.textContent(), 'ABY'));
    add('backspace-only-trailing-break',
        '<p>AB<br></p><p>CD</p>', [
            {kind: 'backspace', start: point('p', 2), end: {...point('p', 2), element: true}},
            continueTyping,
        ], async body => assert.deepEqual(await body.locator('p').allTextContents(), ['ABY', 'CD']));
    add('backspace-from-heading-into-rich-paragraph',
        '<blockquote><h2>AB</h2><p>CD<strong>EF</strong> tail</p></blockquote>', [
            {kind: 'backspace', start: point('h2', 1), end: point('p', 1), backwards: true},
            continueTyping,
        ], async body => {
            assert.equal(await body.locator('h2').textContent(), 'AYDEF tail');
            assert.equal(await body.locator('h2 strong').textContent(), 'EF');
        });
    add('delete-last-item-into-rich-paragraph',
        '<ul><li>Keep</li><li>Drop</li></ul><p>CD<em>EF</em> tail</p>', [
            {kind: 'delete', start: point('li:last-child', 0), end: point('p', 1)},
            continueTyping,
        ], async body => {
            assert.deepEqual(await body.locator('li').allTextContents(), ['Keep']);
            assert.equal(await body.locator('p').textContent(), 'YDEF tail');
            assert.equal(await body.locator('em').textContent(), 'EF');
        });
    add('enter-from-bare-quote-into-paragraph',
        '<ul><li><blockquote>AB<br></blockquote><blockquote><p>CD<em>EF</em></p></blockquote></li></ul>', [
            {kind: 'enter', start: point('blockquote', 2), end: point('p', 1)},
            continueTyping,
        ], async body => {
            assert.deepEqual(await body.locator('blockquote').allTextContents(), ['AB', 'YDEF']);
            assert.equal(await body.locator('p em').textContent(), 'EF');
        });
    add('preserve-explicit-font-weight',
        '<p>AB<span style="font-weight: normal;"><strong>CD</strong></span></p>',
        {kind: 'type', text: 'X', start: point('p', 1), collapsed: true},
        async body => assert.equal(await body.locator('span').evaluate(span => span.style.fontWeight), 'normal'));
    add('trailing-break-with-browser-formatting',
        '<p>AB</p><p><span style="text-wrap-mode: initial;"><br></span></p>',
        {kind: 'type', text: 'X', start: point('p', 1), collapsed: true},
        async body => assert.equal((await fuzzSnapshot(body.page())).html, '<p>AXB</p>'));
    add('soft-break-from-item-to-bare-quote-text',
        '<blockquote><ul><li>Keep</li><li>Drop<ol><li>Nested</li></ol></li></ul>CD</blockquote>', [
            {kind: 'linebreak', start: {...point('ul > li:last-child', 0), element: true},
                end: {...point('blockquote', 1), element: true}},
            continueTyping,
        ], async body => {
            assert.equal(await body.textContent(), 'KeepYCD');
            assert.equal(await body.locator('li:last-child').textContent(), 'Y');
        });
    add('heading-around-pasted-block',
        '<h2 id="chapter">AB<p>CD</p><em>EF</em></h2>',
        {kind: 'format', format: 'h3', start: point('h2 p', 1), collapsed: true},
        async body => assert.equal((await fuzzSnapshot(body.page())).html,
            '<h2 id="chapter">AB</h2><h3>CD</h3><h2><em>EF</em></h2>'));
    add('type-from-quote-into-nested-item',
        '<blockquote><p>AB<strong>CD</strong></p></blockquote><ul><li>Outer<ol><li>EF<em>GH</em></li></ol></li></ul>', [
            {kind: 'type', text: 'X', start: point('p', 1), end: point('ol li', 1), backwards: true},
            continueTyping,
        ], async body => {
            assert.equal(await body.textContent(), 'AXYFGH');
            assert.equal(await body.locator('blockquote p em').textContent(), 'GH');
            assert.equal(await body.locator('ul, ol').count(), 0);
        });
    add('type-from-nested-item-into-later-item',
        '<ul><li>Outer<ol><li>Keep</li><li>Drop</li></ol></li><li>Also</li><li>End<strong>After</strong> tail</li></ul>', [
            {kind: 'type', text: 'X', start: point('ol li:last-child', 0), end: point('strong', 0), backwards: true},
            continueTyping,
        ], async body => {
            assert.equal(await body.textContent(), 'OuterKeepXYAfter tail');
            assert.deepEqual(await body.locator('ol li').allTextContents(), ['Keep', 'XYAfter tail']);
            assert.equal(await body.locator('strong').textContent(), 'After');
        });
    add('type-across-cells-into-list-with-children',
        '<table><tbody><tr><td><p>AB</p></td><td><ul><li>CD<ol><li>EF</li></ol></li></ul></td></tr></tbody></table>', [
            {kind: 'type', text: 'X', start: point('p', 1), end: point('li', 1)},
            continueTyping,
        ], async body => {
            assert.deepEqual(await body.locator('td').allTextContents(), ['AXY', 'DEF']);
            assert.equal(await body.locator('td ul ol li').textContent(), 'EF');
        });
    add('enter-from-list-paragraph-into-formatted-text',
        '<ul><li>Keep</li><li><p>Drop</p></li></ul><p>Also</p><p>End<strong>After</strong> tail</p>', [
            {kind: 'enter', start: point('li p', 0), end: point('strong', 0), backwards: true},
            continueTyping,
        ], async body => {
            assert.equal(await body.textContent(), 'KeepYAfter tail');
            assert.equal(await body.locator('p').last().textContent(), 'YAfter tail');
            assert.match(await body.locator('p').last().locator('strong').textContent(), /After$/u);
        });
    add('enter-from-heading-into-nested-list',
        '<ul><li><blockquote><h2>AB</h2></blockquote><ul><li>Outer<ol><li>Nested</li></ol></li></ul>tail</li></ul>', [
            {kind: 'enter', start: point('h2', 1), end: point('ul ul li', 0)},
            continueTyping,
        ], async body => {
            assert.equal(await body.textContent(), 'AYOuterNestedtail');
            assert.equal(await body.locator('h2').textContent(), 'A');
            assert.equal(await body.locator('ul ul > li').textContent(), 'YOuterNested');
        });
    add('enter-from-heading-into-nested-quote',
        '<ol><li><blockquote><h2>AB</h2><blockquote><p>CD<strong>EF</strong></p></blockquote>'
        + '<ul><li>Nested</li></ul></blockquote></li></ol>', [
            {kind: 'enter', start: point('h2', 1), end: point('p', 0)},
            continueTyping,
        ], async body => {
            assert.equal(await body.textContent(), 'AYCDEFNested');
            assert.equal(await body.locator('blockquote p').textContent(), 'YCDEF');
            assert.equal(await body.locator('strong').textContent(), 'EF');
        });
    add('soft-break-from-code-into-nested-quote',
        '<blockquote><pre>AB</pre><p>Drop</p><blockquote><p>CD<strong>EF</strong></p></blockquote>'
        + '<ul><li>Nested</li></ul></blockquote>', [
            {kind: 'linebreak', start: point('pre', 1), end: point('blockquote blockquote p', 1)},
            continueTyping,
        ], async body => {
            assert.equal(await body.locator('pre').innerText(), 'A\nYDEF');
            assert.equal(await body.locator('pre strong').textContent(), 'EF');
            assert.equal(await body.locator('li').textContent(), 'Nested');
        });
    add('enter-in-bare-list-quote', '<ol><li><blockquote>A<strong>B</strong></blockquote><ul><li>C</li></ul></li></ol>', [
        {kind: 'enter', start: point('strong', 0), collapsed: true},
        {kind: 'type', text: 'X', keepSelection: true},
    ], async body => {
        assert.deepEqual(await body.locator('li > blockquote').allTextContents(), ['A', 'XB']);
        assert.equal(await body.textContent(), 'AXBC');
    });
    const nestedList = '<ul><li>Outer<ol><li>Keep</li><li>Drop</li></ol>';
    add('delete-nested-item-before-bare-parent-text', nestedList + 'tail</li></ul>', [
        {kind: 'delete', a: 0.5, b: 1, backwards: true, edge: 'start'},
        {kind: 'type', text: 'X', keepSelection: true},
    ], async body => {
        assert.deepEqual(await body.locator('ol li').allTextContents(), ['Keep']);
        assert.equal(await body.textContent(), 'OuterKeepXtail');
    });
    add('backspace-into-parent-text', nestedList + '<strong>tail</strong></li></ul>', [
        {kind: 'backspace', start: point('ol li:last-child', 0), end: point('strong', 2)},
        {kind: 'type', text: 'X', keepSelection: true},
    ], async body => {
        assert.deepEqual(await body.locator('ol li').allTextContents(), ['Keep']);
        assert.equal(await body.textContent(), 'OuterKeepXil');
    });
    add('enter-before-bare-list-text', '<ol><li><blockquote><p><span>AB</span></p></blockquote>tail</li></ol>', [
        {kind: 'enter', start: point('span', 1), collapsed: true},
        {kind: 'type', text: 'X', keepSelection: true},
    ], async body => {
        assert.deepEqual(await body.locator('blockquote p').allTextContents(), ['A', 'XB']);
        assert.equal(await body.textContent(), 'AXBtail');
    });
    add('strike-across-list-picture', '<ol><li>before' + picture('A') + '<p>after</p></li></ol>', {
        kind: 'format', format: 'strike', start: point('li', 0), end: point('p', 5), backwards: true,
    }, async body => {
        assert.deepEqual(await body.locator('strike, s').allTextContents(), ['before', 'after']);
        assert.equal(await body.locator('.post-picture[contenteditable]').count(), 0);
        assert.equal(await body.locator('.post-picture > img + .post-caption').textContent(), 'Caption A');
    });
    add('soft-break-from-heading-to-formatted-paragraph',
        '<h3><strong>AB</strong> tail</h3><p>old</p><pre>code</pre><p>CD<strong>EF</strong> tail</p>', [
            {kind: 'linebreak', start: point('strong', 1), end: point('p:last-of-type', 1)},
            {kind: 'type', text: 'X', keepSelection: true},
        ], async body => {
            assert.equal(await body.locator('h3').innerText(), 'A\nXDEF tail');
            assert.equal(await body.locator('h3 br').count(), 1);
        });
    add('type-from-list-across-table-to-paragraph',
        '<ul><li>First</li><li>Second<ol><li>Nested</li></ol></li><li>Third</li></ul>'
        + '<table><tbody><tr><td><br></td><td><br></td></tr></tbody></table><p>End<strong>Keep</strong> tail</p>', [
            {kind: 'type', text: 'X', start: point('ul > li:nth-child(2)', 0), end: point('strong', 0)},
            {kind: 'type', text: 'Y', keepSelection: true},
        ], async body => {
            assert.equal(await body.textContent(), 'FirstXYKeep tail');
            assert.equal(await body.locator('strong').textContent(), 'Keep');
            assert.equal(await body.locator('table').count(), 0);
        });
    add('soft-break-at-start-of-code', '<pre>AB</pre>', {
        kind: 'linebreak', start: point('pre', 0), collapsed: true,
    }, async body => assert.equal(await body.locator('pre').innerText(), '\nAB'));
    add('soft-break-in-code', '<pre>AB</pre>', [
        {kind: 'linebreak', start: point('pre', 1), collapsed: true},
        {kind: 'type', text: 'X', keepSelection: true},
    ], async body => assert.equal(await body.locator('pre').innerText(), 'A\nXB'));
    add('keep-leading-newlines-in-code', '<pre>\n\n\nAB</pre>', {
        kind: 'type', text: 'X', start: point('pre', 2), collapsed: true,
    }, async body => assert.equal(await body.locator('pre').textContent(), '\n\nXAB'));
    add('empty-range-before-grapheme', '<ul><li><span>e\u0301 и 🇷🇺</span></li></ul>', {
        kind: 'delete', start: {...point('li', 0), element: true}, end: point('span', 0),
    }, async body => assert.equal(await body.textContent(), 'e\u0301 и 🇷🇺'));
    add('soft-break-after-list-paragraph', '<ol><li><p>First</p>Second</li></ol>', {
        kind: 'linebreak', collapsed: true, edge: 'start', a: 0.9, b: 0.9,
    }, async body => {
        assert.equal(await body.locator('li').count(), 1);
        assert.equal(await body.locator('li br').count(), 1);
    });
    // Reduced cases from the 38041700 run. Type at the resulting caret as
    // well as checking document order and the save/reopen round trip.
    for (const collapsed of [false, true]) {
        add('enter-before-nested-list-' + (collapsed ? 'caret' : 'selection'),
            '<ul><li><blockquote><p><br><span>outer</span></p></blockquote><ul><li>nested</li></ul></li></ul>', [
                {kind: 'enter', start: point('span', 0), end: point('span', 3), backwards: true, collapsed},
                {kind: 'type', text: 'X', keepSelection: true},
            ], async body => {
                const suffix = collapsed ? 'Xouter' : 'Xer';
                assert.equal(await body.textContent(), suffix + 'nested');
                assert.deepEqual(await body.locator('blockquote p').allTextContents(), ['', suffix]);
                assert.equal(await body.locator('li > ul > li').textContent(), 'nested');
            });
    }
    // Seed 62905318: Chromium split the list item and moved the heading
    // suffix and caret past the nested list. Create the heading via the menu.
    for (const tag of ['h2', 'h3', 'h4']) {
        add('enter-in-' + tag + '-before-nested-list', '<ul><li>AB<ul><li>C</li></ul></li></ul>', [
            {kind: 'format', format: tag, start: point('li', 1), collapsed: true},
            {kind: 'enter', start: point(tag, 1), collapsed: true},
            {kind: 'type', text: 'X', keepSelection: true},
        ], async body => {
            assert.deepEqual(await body.locator('li > ' + tag).allTextContents(), ['A', 'XB']);
            assert.equal(await body.locator('li > ul > li').textContent(), 'C');
            assert.equal(await body.textContent(), 'AXBC');
        });
    }
    add('soft-break-in-heading-before-nested-list',
        '<ol><li><h2><strong>AB</strong></h2><ul><li>C</li></ul></li></ol>' + picture('A'), [
            {kind: 'linebreak', start: point('strong', 1), collapsed: true},
            {kind: 'type', text: 'X', keepSelection: true},
        ], async body => {
            assert.equal(await body.locator('h2').innerText(), 'A\nXB');
            assert.equal(await body.locator('ol').textContent(), 'AXBC');
        });
    add('enter-preserves-marked-text-and-anchors',
        '<ol><li><p id="intro"><strong id="word">beforeafter</strong></p><p>next</p></li></ol>', [
            {kind: 'enter', start: point('strong', 6), collapsed: true},
            {kind: 'type', text: 'X', keepSelection: true},
        ], async body => {
            assert.deepEqual(await body.locator('p strong').allTextContents(), ['before', 'Xafter']);
            assert.equal(await body.locator('#intro').count(), 1);
            assert.equal(await body.locator('#word').count(), 1);
        });
    add('paragraph-after-multiline-italic-paste', '<ol><li>First<br><i>next line</i></li></ol>', [
        {kind: 'paste-text', text: 'Sample', start: point('i', 4), collapsed: true},
        {kind: 'format', format: 'paragraph', start: point('li', 5), collapsed: true},
    ], async body => {
        assert.equal(await body.locator('p p').count(), 0);
        assert.match(await body.locator('p').first().textContent(), /^First/u);
        assert.equal((await body.textContent()).replace(/\s/gu, ''), 'FirstnextSamplenextlinelastlineline');
    });
    add('soft-break-after-formatted-nested-list', '<ul><li><strong>tail</strong></li></ul>', [
        {kind: 'paste-html', text: 'Sample', start: point('strong', 0), collapsed: true},
        {kind: 'linebreak', edge: 'start', a: 0.99, b: 0.99, collapsed: true},
        {kind: 'type', text: 'X', keepSelection: true},
    ], async body => {
        assert.equal(await body.locator('li li:not(ul > li, ol > li)').count(), 0);
        assert.match(await body.textContent(), /Xtail$/u);
    });
    add('paragraph-preserves-formatting-across-pasted-blocks',
        '<ol><li>First<strong><i>one<p>two</p>three</i></strong></li></ol>', {
            kind: 'format', format: 'paragraph', start: point('li', 3), collapsed: true,
        }, async body => {
            assert.deepEqual(await body.locator('p strong i').allTextContents(), ['one', 'two', 'three']);
            assert.deepEqual(await body.locator('p').allTextContents(), ['Firstone', 'two', 'three']);
        });
    add('list-with-bidi-and-pre', '<p><span>שלום مرح<br>با</span></p><pre>line 1\nA &lt; B\nline 3</pre>',
        all('unordered-list'), async body => {
            assert.deepEqual(await body.locator('ul > li').allTextContents(), ['שלום مرحبا', 'line 1A < Bline 3']);
            assert.equal(await body.locator('li br').count(), 3);
        });
    add('quote-across-caption', '<p>One</p>' + picture('A') + '<p>Two</p>', all('quote'), async body => {
        assert.equal(await body.locator('.post-picture > .post-caption').textContent(), 'Caption A');
        assert.equal((await body.locator('blockquote').allTextContents()).join(''), 'OneTwo');
    });
    add('heading-across-cells', '<pre>Start</pre><table><tbody><tr><td>Middle</td><td><p>End</p></td></tr></tbody></table>',
        all('h2'), async body => assert.deepEqual(await body.locator('h2').allTextContents(), ['Start', 'Middle', 'End']));
    add('code-preserves-nested-list', '<ul><li>Outer<ol><li>Inner</li></ol>After</li></ul>', all('code'), async body => {
        assert.deepEqual(await body.locator('li > pre').allTextContents(), ['Outer', 'Inner', 'After']);
        assert.equal(await body.locator('pre ol, pre pre').count(), 0);
    });
    add('paragraph-after-nested-list', '<ul><li>Outer<ol><li>Nested</li></ol></li></ul><p>l.</p>', {
        kind: 'format', format: 'paragraph', start: point('ol li', 6), end: point('p', 2), backwards: true,
    });
    add('caret-in-formatted-pre', '<pre><strong>👩🏽‍💻</strong> tail\ntext</pre>', {
        kind: 'format', format: 'paragraph', start: point('strong', 7), collapsed: true,
    }, async body => assert.equal(await body.locator('p strong').textContent(), '👩🏽‍💻'));
    add('switch-middle-list-item', '<ol start="5"><li>Keep</li><li>Change</li><li>Last</li></ol>', {
        kind: 'format', format: 'unordered-list', start: point('li:nth-child(2)', 2), collapsed: true,
    }, async body => {
        assert.deepEqual(await body.locator('ol').evaluateAll(lists => lists.map(list => list.start)), [5, 7]);
        assert.deepEqual(await body.locator('ul li').allTextContents(), ['Change']);
    });
    tests.push({name: 'delete-all-with-trailing-html', test: {
        runner: 'fuzz-media-state.mjs',
        html: '<p>Before</p>' + picture('A') + '<div class="post-html-block" data-post-html-source="&lt;p&gt;End&lt;/p&gt;"><p>End</p></div>',
        operations: [{kind: 'delete-all'}],
    }});
    for (const {name, test, check} of tests) {
        const session = await openFuzzEditor(browser, origin, test.initial || test.html);
        try {
            if (test.runner === 'fuzz-media-state.mjs') {
                session.expectedImages = (await mediaState(session.page)).images.map(([name]) => name);
                await session.page.route('**/_inplace/post/9', async route => {
                    const data = await formData(route);
                    if (data.get('inplace_action') === 'html_preview') await fulfillPreview(route, data);
                    else await route.fallback();
                });
                for (const operation of test.operations) await timed(applyMediaFuzzAction(session, operation), 12000);
            } else {
                for (const operation of test.operations) await timed(applyFuzzAction(session, {...operation, ui: true}));
                if (check) await check(session.body);
                if (name === 'code-freezes-after-caption' || name === 'code-with-nested-attachments') {
                    const text = await session.body.locator('pre').allTextContents();
                    assert.ok(text.includes('Before') && text.includes('After'));
                    assert.equal(await session.body.locator('pre img').count(), 0);
                }
                if (name === 'list-detaches-image-caption') assert.equal(await session.body.locator('li img').count(), 1, await session.body.innerHTML());
                if (name === 'ordered-list-with-nested-attachments') assert.equal(await session.body.locator('ol li img').count(), 2);
                if (name === 'paragraph-converts-headings-without-duplicating-tables') {
                    assert.equal(await session.body.locator('h2, h3').count(), 0);
                    assert.equal(await session.body.locator('table').count(), 2);
                }
                await timed(historyRoundTrip(session));
            }
            await timed(saveRoundTrip(session), 12000);
            assert.deepEqual(session.errors, [], name + ': browser errors');
        } finally { await timed(session.page.close(), 3000).catch(() => {}); }
        console.log(`${browser.browserType().name()} fuzz regression: ${name}`);
    }
}

async function main() {
    const server = createFixtureServer();
    await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
    try {
        for (const engine of [chromium, firefox, webkit]) {
            if (process.env.EDITOR_TEST_BROWSER && process.env.EDITOR_TEST_BROWSER !== engine.name()) continue;
            const browser = await engine.launch();
            try { await runFuzzRegressions(browser, `http://127.0.0.1:${server.address().port}`); }
            finally { await browser.close(); }
        }
    } finally {
        server.closeAllConnections();
        await new Promise(resolve => server.close(resolve));
    }
}

if (process.argv[1] && import.meta.url === pathToFileURL(process.argv[1]).href) await main();
