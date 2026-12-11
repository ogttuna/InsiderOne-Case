// PostToolUse receives metadata on stdin. Never evaluate tool input as a command or print edited content.
// Docker uses existing images/dependencies, an internal network and disposable storage; no development services.
import { spawn } from 'node:child_process';
import { randomUUID } from 'node:crypto';
import {
    existsSync,
    lstatSync,
    mkdirSync,
    mkdtempSync,
    readFileSync,
    realpathSync,
    rmSync,
    writeFileSync,
} from 'node:fs';
import { tmpdir } from 'node:os';
import { dirname, isAbsolute, join, relative, resolve, sep } from 'node:path';
import { fileURLToPath } from 'node:url';

const nodeCacheDirectories = ['.vite-temp', '.cache', '.vite'];

function prepareNodeCacheMounts(root) {
    const dependencies = join(realpathSync(root), 'node_modules');
    const requireDirectory = (path) => {
        const entry = lstatSync(path);
        if (!entry.isDirectory() || entry.isSymbolicLink())
            throw new Error('Checks not run: node_modules and cache mountpoints must be a directory, not a symlink.');
    };
    requireDirectory(dependencies);
    // Docker cannot create a missing nested mountpoint inside our read-only source bind.
    // Create only these ignored, empty directories; the actual caches stay in disposable tmpfs mounts.
    for (const name of nodeCacheDirectories) {
        const path = join(dependencies, name);
        try {
            mkdirSync(path);
        } catch (error) {
            if (error.code !== 'EEXIST') throw error;
        }
        requireDirectory(path);
    }
}

export function checksFor(input, root) {
    if (input?.hook_event_name !== 'PostToolUse' || !['Edit', 'Write'].includes(input?.tool_name)) return [];
    const file = input?.tool_input?.file_path;
    if (typeof file !== 'string' || !isAbsolute(file)) throw new Error('Missing absolute edited file path.');
    const path = relative(realpathSync(root), realpathSync(file)).split(sep).join('/');
    if (path === '..' || path.startsWith('../') || isAbsolute(path)) return [];
    if (/^(?:vendor|node_modules|storage|public\/build|ai-sessions|docs)\//.test(path)) return [];
    if (/(?:^|\/)\.env(?:\.|$)/.test(path) || /\.(?:md|txt|png|jpe?g|svg|woff2?)$/i.test(path)) return [];
    if (/\.php$/.test(path) || /^(?:composer\.(?:json|lock)|phpunit\.xml|phpstan\.neon|pint\.json)$/.test(path))
        return ['php'];
    if (
        /\.(?:[cm]?js|tsx?|vue|css)$/.test(path) ||
        /^(?:package(?:-lock)?\.json|tsconfig.*\.json|\.claude\/settings\.json)$/.test(path)
    )
        return ['node'];
    if (path === 'Makefile' || /(?:^|\/)Dockerfile$|\.(?:sh|ya?ml|json)$/.test(path)) return ['php', 'node'];
    return [];
}

function docker(args, { signal, timeout = 30_000, allowFailure = false } = {}) {
    return new Promise((resolveResult, reject) => {
        let output = '';
        const child = spawn('docker', args, { signal, timeout, stdio: ['ignore', 'pipe', 'pipe'] });
        const collect = (chunk) => {
            output = (output + chunk.toString()).slice(-12_000);
        };
        child.stdout.on('data', collect);
        child.stderr.on('data', collect);
        child.on('error', reject);
        child.on('close', (code, killed) => {
            if (code === 0 || (allowFailure && code !== null)) resolveResult({ code, output });
            else reject(new Error(`Docker check failed (${killed ?? code}).\n${output}`));
        });
    });
}

export async function runChecks(checks, root) {
    if (checks.length === 0) return '';
    if (
        (checks.includes('php') && !existsSync(join(root, 'vendor/autoload.php'))) ||
        (checks.includes('node') && !existsSync(join(root, 'node_modules/.package-lock.json')))
    ) {
        throw new Error('Checks not run: install project dependencies first with docker compose up.');
    }
    // Docker --mount uses commas as delimiters. Refuse rather than interpret part of a path as another option.
    if (root.includes(',')) throw new Error('Checks not run: the project path must not contain a comma.');
    if (checks.includes('node')) prepareNodeCacheMounts(root);
    const name = `campaign-composer-hook-${randomUUID()}`;
    const network = `${name}-net`;
    const temporary = mkdtempSync(join(tmpdir(), 'campaign-hook-'));
    const emptyEnv = join(temporary, 'empty.env');
    writeFileSync(emptyEnv, '# Isolated checks: no application secrets.\n', { mode: 0o644 });
    const controller = new AbortController();
    const abort = () => controller.abort(new Error('Checks interrupted or timed out; they did not pass.'));
    const timer = setTimeout(abort, 240_000);
    process.on('SIGTERM', abort);
    process.on('SIGINT', abort);
    const containers = [];
    let networkCreated = false;
    let failure;
    const results = [];
    const run = (args, options = {}) => docker(args, { signal: controller.signal, timeout: 240_000, ...options });
    const mounts = [
        '--read-only',
        '--workdir',
        '/var/www/html',
        '--mount',
        `type=bind,src=${root},dst=/var/www/html,readonly`,
        '--mount',
        `type=bind,src=${emptyEnv},dst=/var/www/html/.env,readonly`,
        '--tmpfs',
        // Some tests launch temporary executable fixtures (for example the fake Docker CLI used by hook tests).
        '/tmp:mode=1777,exec',
    ];
    try {
        if (checks.includes('php')) {
            await run(['network', 'create', '--internal', network]);
            networkCreated = true;
            const db = `${name}-db`;
            containers.push(db);
            await run([
                'run',
                '--pull',
                'never',
                '-d',
                '--rm',
                '--name',
                db,
                '--network',
                network,
                '--network-alias',
                'db',
                '--tmpfs',
                '/var/lib/postgresql',
                '-e',
                'POSTGRES_DB=campaign_composer',
                '-e',
                'POSTGRES_USER=campaign_composer',
                '-e',
                'POSTGRES_PASSWORD=hook-only',
                '--mount',
                `type=bind,src=${root}/docker/postgres/initdb,dst=/docker-entrypoint-initdb.d,readonly`,
                'postgres:18-alpine',
            ]);
            let ready = false;
            for (let attempt = 0; attempt < 60; attempt++) {
                const probe = await run(['exec', db, 'pg_isready', '-h', '127.0.0.1', '-U', 'campaign_composer'], {
                    allowFailure: true,
                });
                if (probe.code === 0) {
                    ready = true;
                    break;
                }
                await new Promise((done) => setTimeout(done, 250));
            }
            if (!ready) throw new Error('Isolated test database did not become ready.');
            const php = `${name}-php`;
            containers.push(php);
            const result = await run([
                'run',
                '--pull',
                'never',
                '--rm',
                '--name',
                php,
                '--network',
                network,
                ...mounts,
                '--entrypoint',
                'sh',
                '--tmpfs',
                '/var/www/html/storage:mode=1777',
                '--tmpfs',
                '/var/www/html/bootstrap/cache:mode=1777',
                '-e',
                'APP_ENV=testing',
                '-e',
                'APP_URL=http://localhost:8000',
                '-e',
                'APP_KEY=base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=',
                '-e',
                'APP_CONFIG_CACHE=/tmp/no-cached-config.php',
                '-e',
                'LOG_CHANNEL=stderr',
                '-e',
                'DB_CONNECTION=pgsql',
                '-e',
                'DB_URL=',
                '-e',
                'DB_HOST=db',
                '-e',
                'DB_PORT=5432',
                '-e',
                'DB_DATABASE=campaign_composer_test',
                '-e',
                'DB_USERNAME=campaign_composer_test',
                '-e',
                'DB_PASSWORD=test',
                '-e',
                'ANTHROPIC_MODE=fake',
                '-e',
                'ANTHROPIC_API_KEY=',
                '-e',
                'ANTHROPIC_FAKE_BASE_URL=http://fake-anthropic.invalid',
                '-e',
                'PROVIDER_URL=http://mock-provider.invalid',
                'campaign-composer-php:dev',
                '-c',
                'mkdir -p storage/framework/views storage/framework/sessions storage/framework/cache storage/logs && vendor/bin/pint --test && php vendor/bin/phpunit --colors=never --no-coverage --do-not-cache-result',
            ]);
            results.push(`PHP lint/tests passed. ${result.output.match(/OK \([^\n]+\)/)?.[0] ?? ''}`);
        }
        if (checks.includes('node')) {
            const node = `${name}-node`;
            containers.push(node);
            const result = await run([
                'run',
                '--pull',
                'never',
                '--rm',
                '--name',
                node,
                '--network',
                'none',
                ...mounts,
                '--tmpfs',
                '/root',
                ...nodeCacheDirectories.flatMap((name) => ['--tmpfs', `/var/www/html/node_modules/${name}`]),
                '-e',
                'CI=1',
                '-e',
                'NO_COLOR=1',
                '-e',
                'npm_config_update_notifier=false',
                'node:24-slim',
                'sh',
                '-c',
                'npm run lint && npm run format:check && npm test',
            ]);
            results.push(`Frontend/mock lint/tests passed. ${result.output.match(/Tests\s+[^\n]+/)?.[0] ?? ''}`);
        }
    } catch (error) {
        failure = error;
    } finally {
        clearTimeout(timer);
        // Only names created by this invocation; never compose down, development containers, or shared volumes.
        for (const container of containers.reverse()) {
            try {
                const result = await docker(['rm', '-f', container], { allowFailure: true, timeout: 10_000 });
                if (result.code !== 0 && !result.output.includes('No such container')) throw new Error(result.output);
            } catch {
                failure = new Error(
                    [failure?.message, `Could not remove isolated check container ${container}.`]
                        .filter(Boolean)
                        .join('\n'),
                );
            }
        }
        if (networkCreated) {
            try {
                await docker(['network', 'rm', network], { timeout: 10_000 });
            } catch {
                failure = new Error(
                    [failure?.message, `Could not remove isolated check network ${network}.`]
                        .filter(Boolean)
                        .join('\n'),
                );
            }
        }
        rmSync(temporary, { recursive: true, force: true });
        process.off('SIGTERM', abort);
        process.off('SIGINT', abort);
    }
    if (failure) throw new Error([...results, failure.message].join('\n'));
    return results.join('\n');
}

if (process.argv[1] && resolve(process.argv[1]) === fileURLToPath(import.meta.url)) {
    try {
        let input;
        try {
            input = JSON.parse(readFileSync(0, 'utf8'));
        } catch {
            throw new Error('Invalid hook input JSON; checks were not run.');
        }
        const root = resolve(dirname(fileURLToPath(import.meta.url)), '../..');
        const summary = await runChecks(checksFor(input, root), root);
        if (summary)
            console.log(
                JSON.stringify({ hookSpecificOutput: { hookEventName: 'PostToolUse', additionalContext: summary } }),
            );
    } catch (error) {
        // Exit 2 shows feedback to Claude; PostToolUse cannot undo the edit that already happened.
        console.error(`Lint/test hook did not pass: ${error.message}`);
        process.exitCode = 2;
    }
}
