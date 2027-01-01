import { useState, useCallback, useEffect, useRef } from 'react';
import { isForbiddenError } from '@/lib/forbidden';

export function useFetch<T>(
  fetchFn: () => Promise<T>,
  deps: React.DependencyList = []
): {
  data: T | null;
  loading: boolean;
  error: string | null;
  /** What the request threw, for a screen that words the server’s reason itself. */
  failure: unknown;
  forbidden: boolean;
  refetch: () => Promise<void>;
  refetchSilent: () => Promise<void>;
} {
  const [data, setData] = useState<T | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);
  const [failure, setFailure] = useState<unknown>(null);
  // The request was refused (a `ForbiddenError`): shown as no access, not as a failure.
  const [forbidden, setForbidden] = useState(false);
  const mountedRef = useRef(true);
  const seqRef = useRef(0);

  useEffect(() => {
    mountedRef.current = true;
    return () => {
      mountedRef.current = false;
    };
  }, []);

  // eslint-disable-next-line react-hooks/exhaustive-deps, react-hooks/use-memo
  const stableFetch = useCallback(fetchFn, deps);

  const execute = useCallback(
    async (silent: boolean): Promise<void> => {
      const seq = ++seqRef.current;
      if (!silent) {
        setLoading(true);
      }
      setError(null);
      setFailure(null);
      setForbidden(false);
      try {
        const result = await stableFetch();
        if (mountedRef.current && seq === seqRef.current) {
          setData(result);
        }
      } catch (err: unknown) {
        if (mountedRef.current && seq === seqRef.current) {
          setForbidden(isForbiddenError(err));
          setError(err instanceof Error ? err.message : 'An error occurred');
          setFailure(err);
        }
      } finally {
        if (mountedRef.current && seq === seqRef.current) {
          setLoading(false);
        }
      }
    },
    [stableFetch]
  );

  const refetch = useCallback((): Promise<void> => execute(false), [execute]);
  const refetchSilent = useCallback((): Promise<void> => execute(true), [execute]);

  useEffect(() => {
    const seq = ++seqRef.current;

    const run = async () => {
      setLoading(true);
      setError(null);
      setFailure(null);
      setForbidden(false);
      try {
        const result = await stableFetch();
        if (mountedRef.current && seq === seqRef.current) {
          setData(result);
        }
      } catch (err: unknown) {
        if (mountedRef.current && seq === seqRef.current) {
          setForbidden(isForbiddenError(err));
          setError(err instanceof Error ? err.message : 'An error occurred');
          setFailure(err);
        }
      } finally {
        if (mountedRef.current && seq === seqRef.current) {
          setLoading(false);
        }
      }
    };

    void run();

    return () => {
      seqRef.current += 1;
    };
  }, [stableFetch]);

  return { data, loading, error, failure, forbidden, refetch, refetchSilent };
}
