/**
 * Cliente de la API REST de licitapp (PHP).
 *
 * Reenvía el mismo `Authorization: Bearer` que trajo el cliente MCP: la empresa y el aislamiento
 * de datos los resuelve la API PHP a partir de la key. Este servidor no guarda ni valida keys.
 */

export interface Envelope<T = unknown> {
  ok: boolean;
  data: T;
  meta: Record<string, unknown> & { fuente?: string };
  error: { codigo: string; mensaje: string } | null;
}

export class LicitappError extends Error {
  constructor(
    message: string,
    readonly status: number,
    readonly codigo: string,
  ) {
    super(message);
    this.name = 'LicitappError';
  }
}

export type Parametros = Record<string, string | number | undefined>;

export class LicitappClient {
  constructor(
    private readonly baseUrl: string,
    private readonly authorization: string,
    private readonly timeoutMs = 15000,
    private readonly fetchImpl: typeof fetch = fetch,
  ) {}

  async get<T = unknown>(endpoint: string, params: Parametros = {}, timeoutMs = this.timeoutMs): Promise<Envelope<T>> {
    const url = this.url(endpoint);
    for (const [clave, valor] of Object.entries(params)) {
      if (valor !== undefined && valor !== '') {
        url.searchParams.set(clave, String(valor));
      }
    }
    return this.pedir<T>(url, { headers: { Authorization: this.authorization, Accept: 'application/json' } }, timeoutMs);
  }

  /**
   * Escritura (JSON). La API la aplica a nombre de la persona dueña de la key y la deja en la bitácora;
   * `idempotencia` viaja como Idempotency-Key para que un reintento no duplique lo creado.
   */
  async post<T = unknown>(endpoint: string, cuerpo: Record<string, unknown>, idempotencia?: string): Promise<Envelope<T>> {
    const headers: Record<string, string> = { Authorization: this.authorization, Accept: 'application/json', 'Content-Type': 'application/json' };
    if (idempotencia) headers['Idempotency-Key'] = idempotencia;
    return this.pedir<T>(this.url(endpoint), { method: 'POST', headers, body: JSON.stringify(cuerpo) }, this.timeoutMs);
  }

  private url(endpoint: string): URL {
    return new URL(`${this.baseUrl.replace(/\/+$/, '')}/${endpoint}`);
  }

  private async pedir<T>(url: URL, init: RequestInit, timeoutMs: number): Promise<Envelope<T>> {
    let respuesta: Response;
    try {
      respuesta = await this.fetchImpl(url, { ...init, signal: AbortSignal.timeout(timeoutMs) });
    } catch (e) {
      throw new LicitappError(`No se pudo conectar con la API de licitapp (${(e as Error).message})`, 0, 'sin_conexion');
    }

    let cuerpo: Envelope<T>;
    try {
      cuerpo = (await respuesta.json()) as Envelope<T>;
    } catch {
      throw new LicitappError(`Respuesta inválida de la API de licitapp (HTTP ${respuesta.status})`, respuesta.status, 'respuesta_invalida');
    }
    if (!cuerpo.ok) {
      throw new LicitappError(cuerpo.error?.mensaje ?? `HTTP ${respuesta.status}`, respuesta.status, cuerpo.error?.codigo ?? 'error');
    }
    return cuerpo;
  }
}
