/**
 * Arranque. En cPanel (Application Manager / Passenger) el archivo de inicio es dist/index.js
 * y las variables se definen en el panel; en local se lee mcp/.env si existe.
 */

import { crearApp, VERSION } from './server.js';

const proceso = process as NodeJS.Process & { loadEnvFile?: (ruta?: string) => void };
try {
  proceso.loadEnvFile?.();
} catch {
  // sin .env: se usan las variables del entorno
}

const apiUrl = process.env.LICITAPP_API_URL;
if (!apiUrl) {
  console.error('Falta LICITAPP_API_URL (URL base de la API REST de licitapp)');
  process.exit(1);
}

const puerto = Number(process.env.PORT ?? 3001);
const app = crearApp({ apiUrl, timeoutMs: Number(process.env.LICITAPP_TIMEOUT_MS ?? 15000) });

// Express 5 llama al callback también si no pudo escuchar (p. ej. el puerto ya está ocupado).
app.listen(puerto, (error?: Error) => {
  if (error) {
    console.error(`licitapp-mcp no pudo escuchar en :${puerto}: ${error.message}`);
    process.exit(1);
  }
  console.log(`licitapp-mcp ${VERSION} escuchando en :${puerto} (POST /mcp) → ${apiUrl}`);
});
