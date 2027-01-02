'use client';

import { createContext } from 'react';

/** Called after a form drawn by the block renderer is saved, for a page that goes on from there. */
export const FormSavedContext = createContext<(() => void) | null>(null);
