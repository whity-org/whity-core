import fs from 'fs';
// WHIT-2113: one suspension with everything a person can have, from the administrator's phone, in Arabic.
const src=fs.readFileSync('owner.mjs','utf8').split('// WHIT-2018 and WHIT-2019')[0].replaceAll('out/owner-','out/paused-');
fs.writeFileSync('paused.gen.mjs',src+fs.readFileSync('paused.part.mjs','utf8'));
await import('./paused.gen.mjs');
