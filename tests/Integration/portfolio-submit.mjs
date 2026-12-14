import assert from 'node:assert/strict'
import {execFileSync, spawn} from 'node:child_process'
import {randomBytes, randomUUID} from 'node:crypto'
import {once} from 'node:events'
import {existsSync, mkdtempSync, readFileSync, readdirSync, rmSync, writeFileSync} from 'node:fs'
import {createServer} from 'node:net'
import {tmpdir} from 'node:os'
import {join} from 'node:path'
import {setTimeout as delay} from 'node:timers/promises'
import {fileURLToPath} from 'node:url'

const root = fileURLToPath(new URL('../../', import.meta.url))
const php = process.env.PORTFOLIO_TEST_PHP || 'php'
const directory = mkdtempSync(join(tmpdir(), 'portfolio-submit-'))
const database = join(directory, 'test.sqlite')
const router = join(directory, 'router.php')
const env = {
  ...process.env, APP_ENV: 'testing', APP_DEBUG: 'false',
  APP_CONFIG_CACHE: join(directory, 'config.php'), APP_ROUTES_CACHE: join(directory, 'routes.php'),
  DB_URL: '', DB_CONNECTION: 'sqlite', DB_DATABASE: database,
  APP_KEY: 'base64:' + randomBytes(32).toString('base64'),
  CACHE_STORE: 'file', SESSION_DRIVER: 'array', MAIL_MAILER: 'array', QUEUE_CONNECTION: 'sync',
  TELEGRAM_BOT_TOKEN: 'test-token', TELEGRAM_CHAT_ID: '123', SUBMIT_FIXTURE: directory,
  LARAVEL_STORAGE_PATH: join(directory, 'cli')
}
const servers = []
const cli = (...args) => execFileSync(php, args, {cwd: root, env, encoding: 'utf8'})

async function startServer(instance) {
  const listener = createServer()
  listener.listen(0, '127.0.0.1')
  await once(listener, 'listening')
  const port = listener.address().port
  await new Promise(resolve => listener.close(resolve))

  const server = spawn(php, ['-S', '127.0.0.1:' + port, '-t', 'public', router], {
    cwd: root,
    env: {...env, SUBMIT_INSTANCE: String(instance), LARAVEL_STORAGE_PATH: join(directory, 'storage-' + instance)},
    stdio: ['ignore', 'ignore', 'pipe']
  })
  servers.push(server)
  const [message] = await Promise.race([
    once(server.stderr, 'data'),
    once(server, 'exit').then(([code]) => { throw Error('PHP server exited: ' + code) })
  ])
  assert.match(message.toString(), /Development Server.*started/)
  server.stderr.resume()
  return 'http://127.0.0.1:' + port
}

async function submit(origin, payload, signal = AbortSignal.timeout(10000)) {
  const response = await fetch(origin + '/api/v1/portfolio/submit', {
    method: 'POST',
    headers: {Origin: origin, 'Content-Type': 'application/json'},
    body: JSON.stringify(payload),
    signal
  })
  return {status: response.status, body: await response.json()}
}

try {
  writeFileSync(database, '')
  cli('artisan', 'migrate', '--force')
  writeFileSync(router, String.raw`<?php
$_SERVER['LARAVEL_STORAGE_PATH'] = getenv('LARAVEL_STORAGE_PATH');
require_once 'portfolio/lib/kernel.php';
portfolioKernel();
$directory = getenv('SUBMIT_FIXTURE');
$instance = getenv('SUBMIT_INSTANCE');
if (!app()->environment('testing') || config('database.default') !== 'sqlite'
    || Illuminate\Support\Facades\DB::connection()->getDatabaseName() !== getenv('DB_DATABASE')) {
    http_response_code(500);
    exit;
}
App\Models\Message::creating(function ($message) use ($directory, $instance) {
    if ($message->name === 'Parallel fixture') {
        touch("$directory/insert-$instance");
        $deadline = microtime(true) + 5;
        while (count(glob("$directory/insert-*")) < 2 && microtime(true) < $deadline) {
            usleep(10000);
        }
    }
});
Illuminate\Support\Facades\Http::preventStrayRequests();
Illuminate\Support\Facades\Http::fake([
    'api.telegram.org/*' => function ($request) use ($directory, $instance) {
        file_put_contents("$directory/telegram.jsonl", json_encode($request->data(), JSON_THROW_ON_ERROR)."\n", FILE_APPEND | LOCK_EX);
        if (str_contains($request['text'], 'Parallel fixture')) {
            touch("$directory/notify-$instance");
            $deadline = microtime(true) + 8;
            while (!is_file("$directory/release") && microtime(true) < $deadline) {
                usleep(10000);
            }
            return Illuminate\Support\Facades\Http::response(['ok' => true]);
        }
        return Illuminate\Support\Facades\Http::response(['ok' => false], 400);
    },
]);
require 'public/index.php';`)

  const origins = await Promise.all([startServer(0), startServer(1)])
  const message = '😀<&й'.repeat(875)
  const document = 'https://example.test/'.padEnd(1000, 'a')
  const project = {
    name: 'Parallel fixture', contact: 'qa@example.test', message, budget: 'QA budget',
    deadline: 'QA deadline', document, lang: 'uz', intent: 'project', idempotency_key: randomUUID()
  }
  const success = {status: 201, body: {ok: true, delivery: 'laravel'}}
  const controls = origins.map(() => new AbortController())
  const responses = origins.map((origin, index) => submit(origin, project,
    AbortSignal.any([controls[index].signal, AbortSignal.timeout(10000)]))
    .then(result => ({index, result}), error => ({index, error})))

  const concurrent = await Promise.race(responses)
  assert.deepEqual(concurrent.result, success)
  assert.equal(readdirSync(directory).filter(name => name.startsWith('insert-')).length, 2)
  const lost = 1 - concurrent.index
  for (let attempt = 0; attempt < 200 && !existsSync(join(directory, 'notify-' + lost)); attempt++) {
    await delay(10)
  }
  assert.ok(existsSync(join(directory, 'notify-' + lost)), 'first insert must still be sending when the replay completes')
  controls[lost].abort()
  assert.equal((await responses[lost]).error?.name, 'AbortError')
  writeFileSync(join(directory, 'release'), '')

  assert.deepEqual(await submit(origins[0], project), success)
  assert.deepEqual(await submit(origins[0], {...project, message: 'Changed payload'}), {
    status: 409, body: {ok: false, error: 'idempotency_conflict'}
  })
  assert.deepEqual(await submit(origins[0], {...project, idempotency_key: 'bad'}), {
    status: 422, body: {ok: false, error: 'invalid', fields: ['idempotency_key']}
  })
  const vacancy = {
    ...project, name: 'Vacancy fixture', intent: 'vacancy', lang: 'ru',
    contact: 'https://t.me/qa_fixture', message: 'Vacancy details', deadline: '', document: '', idempotency_key: randomUUID()
  }
  assert.deepEqual(await submit(origins[0], vacancy), success)
  assert.deepEqual(await submit(origins[0], vacancy), success)
  assert.deepEqual(await submit(origins[0], vacancy), {status: 429, body: {ok: false, error: 'rate_limit'}})

  const records = JSON.parse(cli('-r', String.raw`$db = new PDO('sqlite:'.getenv('DB_DATABASE'));
echo json_encode($db->query('SELECT id, email, telegram, body, telegram_delivery FROM messages ORDER BY id')
    ->fetchAll(PDO::FETCH_ASSOC), JSON_THROW_ON_ERROR);`))
  assert.equal(records.length, 2)
  assert.equal(records[0].body, '[Loyiha · UZ]\n\n' + message + '\n\nMuddat: QA deadline\n\nHujjat: ' + document)
  assert.equal(records[0].email, project.contact)
  assert.equal(records[0].telegram_delivery, 'sent')
  assert.equal(records[1].body, '[Vakansiya · RU]\n\nVacancy details')
  assert.equal(records[1].telegram, '@qa_fixture')
  assert.equal(records[1].telegram_delivery, 'failed')

  const notifications = readFileSync(join(directory, 'telegram.jsonl'), 'utf8').trim().split('\n')
    .map(line => JSON.parse(line))
  assert.equal(notifications.length, 2)
  const text = notifications[0].text
  const decoded = text.replace(/<\/?b>/g, '').replace(/&(?:lt|gt|amp);/g, entity =>
    ({'&lt;': '<', '&gt;': '>', '&amp;': '&'})[entity])
  assert.ok(decoded.length <= 4096)
  assert.match(text, new RegExp('#' + records[0].id + '</b>'))
  assert.ok(text.includes('😀&lt;&amp;й') && text.endsWith('…'))
  console.log('PASS: public submit, both intents, validation, rate limit, lost response, concurrent insert, Unicode preview, and delivery status')
} finally {
  // Let a blocked fake response finish even if a test assertion failed.
  writeFileSync(join(directory, 'release'), '')
  await Promise.all(servers.map(async server => {
    if (server.exitCode === null && server.signalCode === null) {
      const exited = once(server, 'exit')
      server.kill()
      await exited
    }
  }))
  rmSync(directory, {recursive: true, force: true})
}
