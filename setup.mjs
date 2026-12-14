// First installation only. Never replace existing secrets or a database.
import { randomBytes } from 'node:crypto'
import { existsSync, readFileSync, writeFileSync } from 'node:fs'
import { fileURLToPath } from 'node:url'

process.chdir(fileURLToPath(new URL('.', import.meta.url)))
const files = ['backend/.env', 'baileys-service/.env']
const db = 'backend/database/database.sqlite'
if ([...files, db].some(existsSync)) {
  console.error('Found existing configuration or database. Setup stopped without changing files.')
  process.exit(1)
}
const secret = randomBytes(32).toString('hex')
const key = randomBytes(32).toString('base64')
const configs = files.map(file => readFileSync(file + '.example', 'utf8')
  .replace(/^APP_KEY=$/m, 'APP_KEY=base64:' + key)
  .replace(/^BAILEYS_SECRET=$/m, 'BAILEYS_SECRET=' + secret))
const options = { mode: 0o600, flag: 'wx' }
files.forEach((file, index) => writeFileSync(file, configs[index], options))
writeFileSync(db, '', options)
console.log('Created local settings. Add TG_API_ID and TG_API_HASH in baileys-service/.env.')
