# Frontend

React application written in JavaScript and JSX, built with Vite. Axios is
configured in `src/api/client.js` for the Laravel API and Sanctum cookies.

From this directory, run `npm install` and then `npm run dev`.

For local development, copy `.env.example` to `.env.local` first. Set
`VITE_API_URL` to the Laravel API base URL; Vite uses its origin to proxy both
`/api` and `/sanctum`, keeping Sanctum requests same-origin in the browser.
In production, configure the web server to serve the frontend and proxy those
paths to Laravel on the same site, or configure Sanctum's trusted origins,
cookies, and credentialed CORS for the chosen deployment.
