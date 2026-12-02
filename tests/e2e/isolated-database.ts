import postgres from 'postgres';

/**
 * The isolated stack's database (compose.e2e.yaml), for scenarios that change recipients while the browser is open.
 * Refuses, before anything is written, unless the connection is that stack's own server (its cluster_name) and
 * database: the same guard the stack's services pass before they start (docker/e2e/assert-isolated-database.php).
 */
export async function isolatedDatabase(): Promise<postgres.Sql> {
    const sql = postgres({
        host: process.env.DB_HOST,
        port: Number(process.env.DB_PORT),
        database: process.env.DB_DATABASE,
        username: process.env.DB_USERNAME,
        password: process.env.DB_PASSWORD,
        max: 1,
        onnotice: () => {},
    });
    const [server] = await sql<{ cluster: string; database: string }[]>`
        select current_setting('cluster_name') as cluster, current_database() as database`;
    const expected = process.env.E2E_DB_CLUSTER ?? '';
    if (expected === '' || server?.cluster !== expected || server.database !== process.env.DB_DATABASE) {
        await sql.end();
        throw new Error(`REFUSED: connected to ${JSON.stringify(server)}, not the isolated stack's database.`);
    }
    return sql;
}
