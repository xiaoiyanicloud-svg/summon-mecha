import { Worker, isMainThread, parentPort, workerData } from 'node:worker_threads'
import { copyBackend, php } from './backend.mjs'
import { overlay } from './regional.mjs'
import { cleanEnv } from './lab.mjs'

// 两次复制和初始化可并行。工作线程只收到本区的安装与 QA 账号，来源和候选清单只读。
export async function preparePair(pair, source, manifest, blank = []) {
  const jobs = pair.map(({ app, batch, dir, region, root, storage, port, serverId, uuid, pid, vendorKey, accounts }) =>
    new Promise((resolve, reject) => {
      const target = { app, batch, dir, region, root, storage, port, serverId, uuid, pid, vendorKey,
        accounts: { app: accounts.app, schema: accounts.schema, region: accounts.region } }
      const worker = new Worker(new URL(import.meta.url), {
        env: cleanEnv(), workerData: { source, target, manifest, mode: blank.includes(region) ? 'structure' : 'legacy' }
      })
      let result
      worker.once('message', report => { result = report })
      worker.once('error', reject)
      worker.once('exit', code => code === 0 && result?.ok ? resolve(result) : reject(new Error('REGION_PREPARE')))
    }))
  const results = await Promise.allSettled(jobs)
  for (const item of results) if (item.status !== 'fulfilled') throw item.reason
  return results.map(s => s.value)
}

if (!isMainThread && workerData?.target) {
  const { source, target, manifest } = workerData
  copyBackend(target, source)
  overlay(target, manifest)
  const result = php(target, 'schema', 'migrate.php', [workerData.mode])
  parentPort.postMessage(result)
}
