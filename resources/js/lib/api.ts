import type { Campaign } from '@/types/campaign';

export interface ApiError {
    message: string;
    code?: string;
    /** Validation errors keyed by field path, e.g. `sms.text`. */
    errors: Record<string, string[]>;
    /** The campaign as it now is, sent with a refused save or approval. */
    campaign?: Campaign;
}

export type ApiResponse<T> = { ok: true; status: number; data: T } | { ok: false; status: number; error: ApiError };

/**
 * JSON request to the app's own API. Resolves with the data or with a readable error; rejects only when the
 * request was aborted, so a superseded request can be ignored by its caller.
 */
export async function api<T>(
    method: 'GET' | 'POST',
    url: string,
    body?: unknown,
    signal?: AbortSignal,
): Promise<ApiResponse<T>> {
    let response: Response;
    try {
        response = await fetch(url, {
            method,
            headers:
                body === undefined
                    ? { Accept: 'application/json' }
                    : { Accept: 'application/json', 'Content-Type': 'application/json' },
            body: body === undefined ? undefined : JSON.stringify(body),
            signal,
        });
    } catch (error) {
        if (signal?.aborted) {
            throw error;
        }
        return { ok: false, status: 0, error: { message: 'Sunucuya ulaşılamadı.', errors: {} } };
    }

    let json: Record<string, unknown> = {};
    try {
        json = (await response.json()) as Record<string, unknown>;
    } catch {
        // Not JSON: handled below by the status code.
    }

    if (response.ok) {
        return { ok: true, status: response.status, data: json.data as T };
    }

    return {
        ok: false,
        status: response.status,
        error: {
            message:
                typeof json.message === 'string' && json.message !== ''
                    ? json.message
                    : `Sunucu hatası (HTTP ${response.status}).`,
            code: typeof json.code === 'string' ? json.code : undefined,
            errors: (json.errors as Record<string, string[]> | undefined) ?? {},
            campaign: json.campaign as Campaign | undefined,
        },
    };
}
