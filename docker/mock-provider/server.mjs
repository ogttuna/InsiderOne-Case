// Entry point of the mock provider service (compose service `mock-provider`, DECISIONS.md §17). Messages are kept in
// PROVIDER_DB (a Docker volume), so they survive restarts. Failure settings: see provider.mjs.
import { mkdirSync } from 'node:fs';
import { dirname } from 'node:path';
import { createProvider, settingsFromEnv } from './provider.mjs';

const PORT = Number(process.env.PORT ?? 8090);
const FILE = process.env.PROVIDER_DB ?? '/data/provider.sqlite';

mkdirSync(dirname(FILE), { recursive: true });
const provider = createProvider({
    file: FILE,
    settings: settingsFromEnv(process.env),
    log: (...parts) => console.log(new Date().toISOString(), ...parts),
});

provider.server.listen(PORT, () =>
    console.log(`mock provider listening on :${PORT}, store ${FILE}, settings ${JSON.stringify(provider.settings)}`),
);

for (const signal of ['SIGTERM', 'SIGINT']) {
    process.on(signal, () => provider.close().then(() => process.exit(0)));
}
