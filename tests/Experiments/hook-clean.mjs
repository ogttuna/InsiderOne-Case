// Independent integration check: never run this inside Vitest (the hook itself runs Vitest).
// Copies tracked/untracked source and installed dependencies; never copies .env or development storage.
// Usage: node tests/Experiments/hook-clean.mjs [records-directory]
import { execFile, execFileSync } from 'node:child_process';
import { createHash } from 'node:crypto';
import { cpSync, existsSync, mkdirSync, mkdtempSync, readFileSync, readdirSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { dirname, join, relative, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { promisify } from 'node:util';

const source = resolve(dirname(fileURLToPath(import.meta.url)), '../..');
const caches = ['.vite-temp', '.cache', '.vite'];
const temporary = mkdtempSync(join(tmpdir(), 'hook-clean-'));
const records = resolve(process.argv[2] ?? join(source, 'storage/experiments/hook-clean', Date.now().toString()));
const hash = (file) => createHash('sha256').update(readFileSync(file)).digest('hex');
const run = promisify(execFile);

try {
    if (
        !existsSync(join(source, 'vendor/autoload.php')) ||
        !existsSync(join(source, 'node_modules/.package-lock.json'))
    )
        throw new Error('Install dependencies with docker compose up first.');
    mkdirSync(records, { recursive: true });
    const files = [
        ...new Set(
            execFileSync('git', ['ls-files', '-co', '--exclude-standard', '-z'], { cwd: source, encoding: 'utf8' })
                .split('\0')
                .filter(Boolean),
        ),
    ].filter(
        (file) =>
            existsSync(join(source, file)) &&
            !/(?:^|\/)\.env(?:\.|$)/.test(file) &&
            !/^(?:vendor|node_modules|storage|public\/build)\//.test(file),
    );
    for (const file of files) {
        mkdirSync(dirname(join(temporary, file)), { recursive: true });
        cpSync(join(source, file), join(temporary, file));
    }
    cpSync(join(source, 'vendor'), join(temporary, 'vendor'), { recursive: true, verbatimSymlinks: true });
    cpSync(join(source, 'node_modules'), join(temporary, 'node_modules'), {
        recursive: true,
        verbatimSymlinks: true,
        // Exclude the cache directories entirely, not merely their contents.
        filter: (path) => !caches.some((name) => relative(join(source, 'node_modules'), path) === name),
    });
    for (const directory of ['storage', 'bootstrap/cache', 'public/build'])
        mkdirSync(join(temporary, directory), { recursive: true });
    writeFileSync(join(temporary, '.env'), 'HOOK_CLEAN_SENTINEL=must-not-change\n');
    const checked = [...files, '.env'];
    const before = Object.fromEntries(checked.map((file) => [file, hash(join(temporary, file))]));
    const verify = () => {
        if (checked.some((file) => hash(join(temporary, file)) !== before[file]))
            throw new Error('Copied source or sentinel .env changed.');
    };
    for (const name of caches)
        if (existsSync(join(temporary, 'node_modules', name))) throw new Error('The cache must initially be absent.');
    const results = [];
    for (let attempt = 1; attempt <= 2; attempt++) {
        const started = Date.now();
        // Import the real hook and run both groups; no fake Docker CLI or development Compose project.
        const code =
            'const {runChecks} = await import(process.argv[2]); console.log(await runChecks(["php", "node"], process.argv[3]));';
        try {
            const result = await run(
                process.execPath,
                [
                    '--input-type=module',
                    '-e',
                    code,
                    'hook-integration-runner',
                    join(temporary, '.claude/hooks/check-after-edit.mjs'),
                    temporary,
                ],
                {
                    cwd: temporary,
                    timeout: 280_000,
                    maxBuffer: 5 * 1024 * 1024,
                },
            );
            writeFileSync(join(records, `run-${attempt}.log`), result.stdout + result.stderr);
        } catch (error) {
            writeFileSync(
                join(records, `run-${attempt}.log`),
                `${error.stdout ?? ''}${error.stderr ?? ''}\n${error.message}`,
            );
            throw error;
        }
        verify();
        if (attempt === 1) {
            for (const name of caches)
                if (readdirSync(join(temporary, 'node_modules', name)).length !== 0)
                    throw new Error('The real cache escaped the disposable tmpfs mount.');
            writeFileSync(join(temporary, 'node_modules/.cache/sentinel.txt'), 'keep');
        } else if (readFileSync(join(temporary, 'node_modules/.cache/sentinel.txt'), 'utf8') !== 'keep') {
            throw new Error('The second run changed an existing cache file.');
        }
        results.push({ attempt, seconds: (Date.now() - started) / 1000, sourceAndEnvUnchanged: true });
    }
    const result = { result: 'PASS', initiallyAbsentCaches: caches, runs: results };
    writeFileSync(join(records, 'result.json'), JSON.stringify(result, null, 2) + '\n');
    console.log(JSON.stringify(result));
} catch (error) {
    console.error(`Clean hook check failed: ${error.message}`);
    process.exitCode = 1;
} finally {
    // Only the copy created by this process. The hook cleans its own Docker resources.
    rmSync(temporary, { recursive: true, force: true });
}
