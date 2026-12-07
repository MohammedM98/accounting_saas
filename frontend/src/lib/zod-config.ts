import { z } from 'zod';

// SB-10: the policy refuses eval, so zod's compiled parsers can never run; without this its probe
// (`Function('')`) is refused and reported on every page that builds a schema. Imported first by
// main.tsx, before any module that builds one.
z.config({ jitless: true });
