import { domainList, editDistance, suggestEmail } from '@/lib/email-domain-hint';

const DOMAINS = ['learnco.example.edu'];

describe('suggestEmail (WHIT-1686)', () => {
  it('fixes a wrong ending', () => {
    expect(suggestEmail('sam@learnco.example.com', DOMAINS)).toBe('sam@learnco.example.edu');
    expect(suggestEmail('sam@learnco.edu.com', DOMAINS)).toBe('sam@learnco.example.edu');
  });

  it('fixes a small slip', () => {
    expect(suggestEmail('sam@lernco.example.edu', DOMAINS)).toBe('sam@learnco.example.edu');
    expect(suggestEmail('sam@learnco.exmaple.edu', DOMAINS)).toBe('sam@learnco.example.edu');
  });

  it('says nothing for a right address, one still being typed, or another provider', () => {
    expect(suggestEmail('sam@learnco.example.edu', DOMAINS)).toBeNull();
    expect(suggestEmail('sam@LEARNCO.example.edu', DOMAINS)).toBeNull();
    expect(suggestEmail('sam@learnco.exa', DOMAINS)).toBeNull();
    expect(suggestEmail('sam@learnco', DOMAINS)).toBeNull();
    expect(suggestEmail('sam@gmail.com', DOMAINS)).toBeNull();
    expect(suggestEmail('sam', DOMAINS)).toBeNull();
    expect(suggestEmail('sam@learnco.example.com', [])).toBeNull();
  });

  it('does not guess between two equally close domains', () => {
    expect(suggestEmail('sam@orbit.example.org', ['orbit.example.edu', 'orbit.example.net'])).toBeNull();
    expect(suggestEmail('sam@northwnd.example.edu', ['northwind.example.edu', 'sunrise.example.edu'])).toBe(
      'sam@northwind.example.edu'
    );
  });

  it('measures edits and writes the list as people do', () => {
    expect(editDistance('kitten', 'sitting')).toBe(3);
    expect(domainList(['a.example.edu', 'b.example.edu'])).toBe('@a.example.edu, @b.example.edu');
  });
});
