import { readFileSync } from 'node:fs'
import { join } from 'node:path'
import { describe, expect, it } from 'vitest'
import { parse } from 'yaml'

// GitHub keeps one running and one pending run per concurrency group, and cancels the pending one
// when another is queued. A group shared by every push to `main` would let a merge cancel the
// previous merge's run, leaving a commit that no release can tag (#94).
const WORKFLOW = parse(readFileSync(join(import.meta.dirname, '..', '.github', 'workflows', 'ci.yml'), 'utf8'))

describe('the concurrency group in ci.yml', () => {
    it('keys a pull request on its ref and every other run on its commit', () => {
        expect(WORKFLOW.concurrency.group)
            .toBe("${{ github.workflow }}-${{ github.event_name == 'pull_request' && github.ref || github.sha }}")
    })

    it('still cancels the stale run of a pull request, and of nothing else', () => {
        expect(WORKFLOW.concurrency['cancel-in-progress']).toBe("${{ github.event_name == 'pull_request' }}")
    })
})
