import assert from 'node:assert/strict'
import {execFileSync, spawn} from 'node:child_process'
import {randomBytes} from 'node:crypto'
import {once} from 'node:events'
import {existsSync, mkdtempSync, readFileSync, rmSync, writeFileSync} from 'node:fs'
import {createServer} from 'node:net'
import {tmpdir} from 'node:os'
import {join} from 'node:path'
import {fileURLToPath} from 'node:url'

const root = fileURLToPath(new URL('../../', import.meta.url))
const php = process.env.PORTFOLIO_TEST_PHP || 'php'
const owner = 'owner@example.test'
const nextEmail = 'renamed@example.test'
const other = 'other@example.test'
const current = randomBytes(18).toString('hex')
const nextPassword = randomBytes(18).toString('hex')
const recoveredPassword = randomBytes(18).toString('hex')
const directory = mkdtempSync(join(tmpdir(), 'portfolio-account-'))
const database = join(directory, 'test.sqlite')
const capturedMail = join(directory, 'captured-mail.json')
const router = join(directory, 'router.php')
writeFileSync(database, '')
const env = {
  ...process.env, APP_ENV: 'testing', APP_DEBUG: 'false', DB_URL: '', DB_CONNECTION: 'sqlite',
  DB_DATABASE: database, APP_KEY: 'base64:' + randomBytes(32).toString('base64'),
  CACHE_STORE: 'array', SESSION_DRIVER: 'array', MAIL_MAILER: 'array', QUEUE_CONNECTION: 'sync',
  PORTFOLIO_DATA: directory, PORTFOLIO_ADMIN_EMAIL: owner,
  ADMIN_QA_OWNER: owner, ADMIN_QA_OTHER: other, ADMIN_QA_PASSWORD: current,
  ADMIN_QA_MAIL: capturedMail, PORTFOLIO_RECOVERY_MAILER: 'array'
}
// Keep the production rate limiter persistent across requests in this test.
env.CACHE_STORE = 'file'
env.LARAVEL_STORAGE_PATH = directory
const artisan = (...args) => execFileSync(php, args, {cwd: root, env, stdio: 'pipe'})
let child
try {
  artisan('artisan', 'migrate', '--force')
  artisan('-r', String.raw`require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if (!app()->environment('testing') || config('database.default') !== 'sqlite'
    || Illuminate\Support\Facades\DB::connection()->getDatabaseName() !== getenv('DB_DATABASE')) exit(10);
foreach (['ADMIN_QA_OWNER', 'ADMIN_QA_OTHER'] as $key) {
    App\Models\User::create([
        'name' => 'QA', 'email' => getenv($key), 'password' => getenv('ADMIN_QA_PASSWORD'),
    ]);
}`)
  const listener = createServer()
  listener.listen(0, '127.0.0.1')
  await once(listener, 'listening')
  const port = listener.address().port
  await new Promise(resolve => listener.close(resolve))
  const origin = 'http://127.0.0.1:' + port
  writeFileSync(router, String.raw`<?php
require_once 'portfolio/lib/kernel.php';
portfolioKernel();
Illuminate\Support\Facades\Event::listen(Illuminate\Mail\Events\MessageSent::class, function ($event) {
    file_put_contents(getenv('ADMIN_QA_MAIL'), json_encode([
        'recipient' => $event->message->getTo()[0]->getAddress(),
        'message' => $event->message->getTextBody(),
    ], JSON_THROW_ON_ERROR));
});
require 'public/index.php';`)
  child = spawn(php, ['-S', '127.0.0.1:' + port, '-t', 'public', router],
    {cwd: root, env, stdio: ['ignore', 'ignore', 'pipe']})
  await Promise.race([
    once(child.stderr, 'data'),
    once(child, 'exit').then(([code]) => { throw Error('PHP server exited: ' + code) })
  ])
  child.stderr.resume()

  const browser = () => {
    let cookie = '', csrf = ''
    const call = async (action, body, status = 200, invalidCsrf = false) => {
      const response = await fetch(origin + '/api/v1/portfolio/admin?action=' + action, {
        method: body ? 'POST' : 'GET',
        headers: {origin, cookie, 'Content-Type': 'application/json', 'X-CSRF-Token': invalidCsrf ? 'invalid' : csrf},
        body: body ? JSON.stringify(body) : undefined,
        signal: AbortSignal.timeout(5000)
      })
      if (response.headers.has('set-cookie')) cookie = response.headers.get('set-cookie').split(';')[0]
      const data = await response.json()
      if (data.csrf) csrf = data.csrf
      assert.equal(response.status, status, action + ' ' + (data.error || ''))
      return data
    }
    return {call, login: (email, password, status) => call('login', {email, password}, status)}
  }

  const primary = browser(), secondary = browser()
  await primary.call('session')
  await secondary.call('session')
  const emailBody = {change: 'email', email: nextEmail, currentPassword: current}
  assert.equal((await primary.call('account', emailBody, 401)).error, 'unauthorized')
  assert.equal((await primary.login(owner, current)).auth, true)
  assert.equal((await secondary.login(owner, current)).auth, true)
  assert.equal((await primary.call('account', emailBody, 403, true)).error, 'csrf')
  assert.equal((await primary.call('account', {...emailBody, currentPassword: 'incorrect'}, 422)).error, 'current_password')
  assert.equal((await primary.call('account', {...emailBody, email: other.toUpperCase()}, 409)).error, 'account_email_exists')
  assert.equal((await primary.call('account', {...emailBody, email: owner}, 422)).error, 'account_unchanged_email')
  assert.equal((await primary.call('session')).email, owner)
  assert.equal((await primary.call('account', emailBody)).auth, false)
  assert.equal((await secondary.call('session')).auth, false)
  await primary.login(owner, current, 401)
  assert.equal((await primary.login(nextEmail, current)).email, nextEmail)
  assert.equal((await secondary.login(nextEmail, current)).auth, true)

  const passwordBody = {change: 'password', currentPassword: current, password: nextPassword}
  assert.equal((await primary.call('account', {...passwordBody, confirmation: 'mismatch'}, 422)).error, 'account_confirmation')
  assert.equal((await primary.call('account', {...passwordBody, password: '😀'.repeat(19), confirmation: '😀'.repeat(19)}, 422)).error, 'account_password')
  assert.equal((await primary.call('account', {...passwordBody, confirmation: nextPassword})).auth, false)
  assert.equal((await secondary.call('session')).auth, false)
  await primary.login(nextEmail, current, 401)
  assert.equal((await primary.login(nextEmail, nextPassword)).email, nextEmail)
  await secondary.login(other, current, 401)
  console.log('PASS: current password, CSRF, uniqueness, configured owner binding, token revocation, and login with new credentials')

  const recovery = browser()
  assert.equal((await recovery.call('session')).recoveryAvailable, true)
  const send = {email: nextEmail}
  assert.equal((await recovery.call('forgot-password', send, 403, true)).error, 'csrf')
  const wrong = await recovery.call('forgot-password', {email: other})
  assert.equal(existsSync(capturedMail), false)
  assert.deepEqual(await recovery.call('forgot-password', send), wrong)
  const mail = JSON.parse(readFileSync(capturedMail, 'utf8'))
  assert.equal(mail.recipient, nextEmail)
  const token = mail.message.match(/#reset=([a-f0-9]{64})/)?.[1]
  assert.ok(token, 'expected a recovery token in the message')
  const reset = {token, password: recoveredPassword, confirmation: recoveredPassword}
  assert.equal((await recovery.call('reset-password', {...reset, token: 'f'.repeat(64)}, 422)).error, 'recovery_link')
  artisan('-r', String.raw`require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
Illuminate\Support\Facades\DB::table('password_reset_tokens')->update(['created_at' => now()->subMinutes(31)]);`)
  assert.equal((await recovery.call('reset-password', reset, 422)).error, 'recovery_link')
  await recovery.call('forgot-password', send)
  const fresh = JSON.parse(readFileSync(capturedMail, 'utf8')).message.match(/#reset=([a-f0-9]{64})/)?.[1]
  assert.ok(fresh && fresh !== token, 'expected a fresh recovery token')
  assert.equal((await recovery.call('reset-password', {...reset, token: fresh})).auth, false)
  assert.equal((await recovery.call('reset-password', {...reset, token: fresh}, 422)).error, 'recovery_link')
  assert.equal((await primary.call('session')).auth, false)
  await recovery.login(nextEmail, nextPassword, 401)
  assert.equal((await recovery.login(nextEmail, recoveredPassword)).auth, true)
  console.log('PASS: email delivery, account privacy, token expiration and reuse, revoked sessions, and recovered login')
} finally {
  if (child && child.exitCode === null) {
    const exited = once(child, 'exit')
    child.kill()
    await exited
  }
  rmSync(directory, {recursive: true, force: true})
}
