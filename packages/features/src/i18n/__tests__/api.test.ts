/** @jest-environment node */
import { fetchLanguageSettings, updateLanguagePreference } from '../api'

const answers: Response[] = []
const realFetch = global.fetch

beforeEach(() => {
  answers.length = 0
  global.fetch = (async () => {
    const answer = new Response('{"error":"Authentication required"}', { status: 401 })
    answers.push(answer)
    return answer
  }) as typeof fetch
})
afterEach(() => {
  global.fetch = realFetch
})

it('reads a refusal to the end when nobody is signed in, or the page never goes idle', async () => {
  expect(await fetchLanguageSettings()).toBeNull()
  expect(await updateLanguagePreference('ar')).toEqual({ status: 'anonymous' })

  expect(answers).toHaveLength(2)
  expect(answers.every((answer) => answer.bodyUsed)).toBe(true)
})
