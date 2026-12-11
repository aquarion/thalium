import { initOtelBrowserErrors } from "@istic-co/otel-browser-errors";

// Uncaught errors and unhandled rejections go to SigNoz as frontend.error spans. A no-op when
// no endpoint was baked into the build (local dev).
//
// Kept in its own module and imported first by app.js: an import is evaluated before any code
// in the importing module's body, so init written in app.js itself would run after the other
// imports, and an error while they load would go unreported.
try {
    initOtelBrowserErrors({
        endpoint: import.meta.env.VITE_OTEL_EXPORTER_OTLP_ENDPOINT,
        serviceName: `${import.meta.env.VITE_APP_NAME}-frontend`,
        serviceVersion: import.meta.env.VITE_APP_VERSION,
        environment: import.meta.env.VITE_APP_ENV,
        revision: import.meta.env.VITE_APP_PR_NUMBER,
        branch: import.meta.env.VITE_APP_BRANCH,
    });
} catch (err) {
    console.error("[otel] Failed to initialize browser error reporting:", err);
}
