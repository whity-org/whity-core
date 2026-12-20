/**
 * PI.1: `{product}` in any string reads the installation's product name, so
 * an installation that goes by another name never says "Whity" where it means
 * the product. Without a name, or without a provider, it reads Whity.
 */

import { render, screen } from '@testing-library/react'

import { LanguageContext } from '../LanguageProvider'
import type { LanguageContextValue } from '../types'
import { useTranslation } from '../useTranslation'
import { useRichTranslation } from '../useRichTranslation'
import { globalVars } from '../productName'

function Plain({ vars }: { vars?: Record<string, string> }) {
  const t = useTranslation('common')
  return <p data-testid="plain">{t('x', 'Install {product} on your phone', vars)}</p>
}

function Rich() {
  const t = useRichTranslation('common')
  return <p data-testid="rich">{t('y', 'Open <0>{product}</0> now', undefined, [<strong key="s" />])}</p>
}

function withName(productName: string | undefined, children: React.ReactNode) {
  const value = {
    productName,
    getTranslation: (_d: string, _k: string, fallback: string) => fallback,
  } as unknown as LanguageContextValue
  return <LanguageContext.Provider value={value}>{children}</LanguageContext.Provider>
}

describe('{product}', () => {
  it('reads Whity with no provider', () => {
    render(<Plain />)
    expect(screen.getByTestId('plain')).toHaveTextContent('Install Whity on your phone')
  })

  it("reads the installation's name in plain and rich strings", () => {
    render(withName('Example Suite', <><Plain /><Rich /></>))
    expect(screen.getByTestId('plain')).toHaveTextContent('Install Example Suite on your phone')
    expect(screen.getByTestId('rich')).toHaveTextContent('Open Example Suite now')
  })

  it('reads Whity when the name is blank', () => {
    render(withName('  ', <Plain />))
    expect(screen.getByTestId('plain')).toHaveTextContent('Install Whity on your phone')
  })

  it("lets a caller's own {product} win", () => {
    render(withName('Example Suite', <Plain vars={{ product: 'Taskaat' }} />))
    expect(screen.getByTestId('plain')).toHaveTextContent('Install Taskaat on your phone')
  })

  it('globalVars falls back to Whity', () => {
    expect(globalVars(undefined)).toEqual({ product: 'Whity' })
  })
})
