import { spawnSync } from 'node:child_process';
import {
    chmodSync,
    copyFileSync,
    lstatSync,
    mkdirSync,
    mkdtempSync,
    readFileSync,
    readdirSync,
    rmSync,
    symlinkSync,
    writeFileSync,
} from 'node:fs';
import { tmpdir } from 'node:os';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { afterEach, describe, expect, it } from 'vitest';
import { checksFor } from './check-after-edit.mjs';

const directories = [];
const source = dirname(fileURLToPath(import.meta.url));
const event = (path, tool = 'Edit') => ({
    hook_event_name: 'PostToolUse',
    tool_name: tool,
    tool_input: { file_path: path },
});
function fixture() {
    const directory = mkdtempSync(join(tmpdir(), 'hook-test-'));
    directories.push(directory);
    // A literal shell-looking path must stay data, including when passed on to Docker.
    const root = join(directory, 'project space $(touch SHOULD_NOT_EXIST)');
    mkdirSync(root);
    const file = (name, contents = '') => {
        const path = join(root, name);
        mkdirSync(dirname(path), { recursive: true });
        writeFileSync(path, contents);
        return path;
    };
    file('vendor/autoload.php');
    file('node_modules/.package-lock.json', '{}');
    file('.claude/hooks/check-after-edit.mjs');
    copyFileSync(join(source, 'check-after-edit.mjs'), join(root, '.claude/hooks/check-after-edit.mjs'));
    const log = join(directory, 'docker.jsonl');
    const docker = file(
        'bin/docker',
        `#!/usr/bin/env node
const fs = require('node:fs');
const args = process.argv.slice(2);
fs.appendFileSync(process.env.HOOK_TEST_LOG, JSON.stringify(args) + '\\n');
if (args[0] === 'rm' && process.env.HOOK_TEST_FAIL === 'cleanup') {
  console.error('cleanup failed'); process.exit(1);
}
if (args.some(a => a.includes('vendor/bin/pint')) && process.env.HOOK_TEST_FAIL === 'php') {
  console.error('PHP_UNIT_FAILURE_SENTINEL'); process.exit(1);
}
if (args.some(a => a.includes('npm test')) && process.env.HOOK_TEST_FAIL === 'node') {
  console.error('VITEST_FAILURE_SENTINEL'); process.exit(1);
}
console.log('fixture command succeeded');
`,
    );
    chmodSync(docker, 0o755);
    return { root, directory, file, log };
}
function invoke(setup, input, failure = '') {
    const result = spawnSync(process.execPath, [join(setup.root, '.claude/hooks/check-after-edit.mjs')], {
        input: typeof input === 'string' ? input : JSON.stringify(input),
        encoding: 'utf8',
        timeout: 10_000,
        cwd: setup.directory,
        env: {
            ...process.env,
            PATH: `${join(setup.root, 'bin')}:${process.env.PATH}`,
            HOOK_TEST_LOG: setup.log,
            HOOK_TEST_FAIL: failure,
            ANTHROPIC_MODE: 'real',
            DB_URL: 'should-not-be-forwarded',
        },
    });
    const calls = (() => {
        try {
            return readFileSync(setup.log, 'utf8').trim().split('\n').map(JSON.parse);
        } catch {
            return [];
        }
    })();
    return { ...result, calls };
}
afterEach(() => {
    for (const directory of directories.splice(0)) rmSync(directory, { recursive: true, force: true });
});

describe('post-edit check scope', () => {
    it.each([
        ['app/Delivery/MessageSender.php', ['php']],
        ['composer.lock', ['php']],
        ['resources/js/pages/CampaignPage.vue', ['node']],
        ['docker/fake-anthropic/brief.mjs', ['node']],
        ['.claude/settings.json', ['node']],
        ['compose.yaml', ['php', 'node']],
        ['README.md', []],
        ['docs/PLAN.md', []],
        ['.env', []],
        ['.env.example', []],
        ['vendor/ThirdParty.php', []],
        ['storage/temporary.js', []],
    ])('%s selects the relevant checks', (path, checks) => {
        const setup = fixture();
        expect(checksFor(event(setup.file(path)), setup.root)).toEqual(checks);
    });
    it('ignores other tools and refuses to follow a symlink outside the project', () => {
        const setup = fixture();
        const outside = join(setup.directory, 'outside.php');
        writeFileSync(outside, '<?php');
        const link = join(setup.root, 'linked.php');
        symlinkSync(outside, link);
        expect(checksFor(event(link), setup.root)).toEqual([]);
        expect(checksFor(event(outside), setup.root)).toEqual([]);
        expect(checksFor(event(link, 'Read'), setup.root)).toEqual([]);
    });
    it('does not print malformed input or launch checks without a usable absolute path', () => {
        const setup = fixture();
        const broken = invoke(setup, 'INVALID_PRIVATE_CONTENT');
        expect(broken.status).toBe(2);
        expect(broken.stderr).not.toContain('INVALID_PRIVATE_CONTENT');
        expect(broken.calls).toEqual([]);
        const relative = invoke(setup, event('app/Foo.php'));
        expect(relative.status).toBe(2);
        expect(relative.calls).toEqual([]);
    });
    it('skips documentation without invoking Docker or claiming tests passed', () => {
        const setup = fixture();
        const result = invoke(setup, event(setup.file('README.md'), 'Write'));
        expect(result.status).toBe(0);
        expect(result.stdout).toBe('');
        expect(result.calls).toEqual([]);
    });
});

describe('isolated check execution', () => {
    it('prepares missing cache mountpoints and preserves existing files on a second run', () => {
        const setup = fixture();
        const input = event(setup.file('resources/js/foo.ts'));
        expect(invoke(setup, input).status).toBe(0);
        for (const name of ['.vite-temp', '.cache', '.vite']) {
            expect(lstatSync(join(setup.root, 'node_modules', name)).isDirectory()).toBe(true);
        }
        const marker = setup.file('node_modules/.cache/existing.txt', 'keep');
        expect(invoke(setup, input).status).toBe(0);
        expect(readFileSync(marker, 'utf8')).toBe('keep');
    });
    it.each(['node_modules', 'node_modules/.vite-temp', 'node_modules/.cache', 'node_modules/.vite'])(
        'refuses a symlink at %s before starting Docker',
        (path) => {
            const setup = fixture();
            const outside = join(setup.directory, 'outside');
            mkdirSync(outside);
            writeFileSync(join(outside, '.package-lock.json'), '{}');
            rmSync(join(setup.root, path), { recursive: true, force: true });
            symlinkSync(outside, join(setup.root, path));
            const result = invoke(setup, event(setup.file('resources/js/foo.ts')));
            expect(result.status).toBe(2);
            expect(result.stderr).toContain('must be a directory, not a symlink');
            expect(result.calls).toEqual([]);
            expect(readdirSync(outside)).toEqual(['.package-lock.json']);
            expect(lstatSync(join(setup.root, path)).isSymbolicLink()).toBe(true);
        },
    );
    it('refuses a file at a cache mountpoint without replacing it', () => {
        const setup = fixture();
        const file = setup.file('node_modules/.cache', 'keep');
        const result = invoke(setup, event(setup.file('resources/js/foo.ts')));
        expect(result.status).toBe(2);
        expect(result.calls).toEqual([]);
        expect(readFileSync(file, 'utf8')).toBe('keep');
    });
    it('uses private disposable resources, masks .env and does not forward development settings', () => {
        const setup = fixture();
        const result = invoke(setup, event(setup.file('Makefile')));
        expect(result.status).toBe(0);
        expect(JSON.parse(result.stdout).hookSpecificOutput.additionalContext).toContain('PHP lint/tests passed');
        const starts = result.calls.filter((args) => args[0] === 'run');
        expect(starts).toHaveLength(3);
        const php = starts.find((args) => args.includes('campaign-composer-php:dev'));
        const node = starts.find((args) => args.includes('node:24-slim'));
        expect(php).toEqual(
            expect.arrayContaining([
                '--read-only',
                'ANTHROPIC_MODE=fake',
                'ANTHROPIC_API_KEY=',
                'DB_URL=',
                'DB_DATABASE=campaign_composer_test',
            ]),
        );
        expect(php.some((arg) => arg.endsWith('dst=/var/www/html/.env,readonly'))).toBe(true);
        expect(php).toContain(`type=bind,src=${setup.root},dst=/var/www/html,readonly`);
        // The SDK/HTTP fakes match these exact origins. A different invalid hostname is safe but breaks the suite.
        const phpunit = readFileSync(resolve(source, '../../phpunit.xml'), 'utf8');
        for (const key of ['ANTHROPIC_FAKE_BASE_URL', 'PROVIDER_URL']) {
            const expected = phpunit.match(new RegExp(`name="${key}" value="([^"]+)"`))?.[1];
            expect(expected).toBeTruthy();
            expect(php).toContain(`${key}=${expected}`);
        }
        expect(node.slice(node.indexOf('--network'), node.indexOf('--network') + 2)).toEqual(['--network', 'none']);
        expect(result.calls.some((args) => args[0] === 'network' && args.includes('--internal'))).toBe(true);
        expect(result.calls.flat()).not.toContain('should-not-be-forwarded');
        expect(result.calls.some((args) => args.includes('compose'))).toBe(false);
        const names = starts.map((args) => args[args.indexOf('--name') + 1]);
        expect(names.every((name) => /^campaign-composer-hook-[a-f0-9-]+-(?:db|php|node)$/.test(name))).toBe(true);
        expect(
            result.calls
                .filter((args) => args[0] === 'rm')
                .map((args) => args[2])
                .sort(),
        ).toEqual([...names].sort());
        expect(result.calls.at(-1).slice(0, 2)).toEqual(['network', 'rm']);
        expect(() => readFileSync(join(setup.directory, 'SHOULD_NOT_EXIST'))).toThrow();
    });
    it.each([
        ['php', 'app/Foo.php', 'PHP_UNIT_FAILURE_SENTINEL'],
        ['node', 'resources/js/foo.ts', 'VITEST_FAILURE_SENTINEL'],
    ])('reports a %s failure with exit 2 and still cleans up', (failure, path, marker) => {
        const setup = fixture();
        const result = invoke(setup, event(setup.file(path)), failure);
        expect(result.status).toBe(2);
        expect(result.stderr).toContain(marker);
        expect(result.stdout).not.toContain('passed');
        expect(result.calls.some((args) => args[0] === 'rm' && args[2].endsWith(`-${failure}`))).toBe(true);
        if (failure === 'php') expect(result.calls.at(-1).slice(0, 2)).toEqual(['network', 'rm']);
    });
    it('reports missing dependencies rather than installing them or returning success', () => {
        const setup = fixture();
        rmSync(join(setup.root, 'vendor/autoload.php'));
        const result = invoke(setup, event(setup.file('app/Foo.php')));
        expect(result.status).toBe(2);
        expect(result.stderr).toContain('install project dependencies');
        expect(result.calls).toEqual([]);
    });
    it('reports cleanup failures even when lint and tests succeeded', () => {
        const setup = fixture();
        const result = invoke(setup, event(setup.file('resources/js/foo.ts')), 'cleanup');
        expect(result.status).toBe(2);
        expect(result.stderr).toContain('Could not remove isolated check container');
        expect(result.stdout).toBe('');
    });
    it('keeps the shared configuration on standard permission/hook keys', () => {
        const settings = JSON.parse(readFileSync(resolve(source, '../settings.json'), 'utf8'));
        expect(settings.permissions.deny).toEqual(expect.arrayContaining(['Read(/**/.env)', 'Edit(/**/.env)']));
        expect(settings.permissions.deny.some((rule) => rule.includes('.env.example'))).toBe(false);
        expect(settings.hooks.PostToolUse[0].matcher).toBe('Edit|Write');
        expect(settings.hooks.PostToolUse[0].hooks[0].command).toBe(
            'node "${CLAUDE_PROJECT_DIR}/.claude/hooks/check-after-edit.mjs"',
        );
        expect(settings.hooks.PostToolUse[0].hooks[0].timeout).toBeGreaterThan(240);
        expect(settings.permissions.allow).toBeUndefined();
    });
});
