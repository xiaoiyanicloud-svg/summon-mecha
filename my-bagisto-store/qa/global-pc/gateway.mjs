import { portalReplay, closedSite } from './portals.mjs'
import path from 'node:path'
import { pathToFileURL } from 'node:url'
import { entries } from './entry.mjs'
import { local } from './regional.mjs'
import { browserSession } from './browser.mjs'

const [source, output, website, tools, ...manifest] = process.argv.slice(2)
const { gatewayTest } = await import(pathToFileURL(path.resolve(tools, 'global-pc-entry.mjs')))
await entries({ source, output, manifest, full: true, closed: portalReplay,
  website: run => gatewayTest(website, { local, browserSession }, async (base, through) => {
    const closed = await closedSite(base)
    return run(base, async handles => ({ closed, ...await through(handles) }))
  }) })
