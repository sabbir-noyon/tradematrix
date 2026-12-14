import type { createElement, Fragment as ReactFragment, useEffect as ReactEffect, useMemo as ReactMemo, useRef as ReactRef, useState as ReactState } from 'react';
import { normalizeFailure, RequestError } from './transport';
import { operationId } from './transport';

export type Binding = { currency: string; decimals: number };
export type Access = { rules: boolean; groups: boolean; settings: boolean };
export type ModulesProps = {
  binding: Binding | null;
  access: Access;
  active?: boolean;
  links: { products?: string; categories?: string; users?: string };
  lookup?: { products: boolean; categories: boolean; users: boolean };
};

type Options = { method?: string; data?: unknown; signal?: AbortSignal };

type Runtime = {
  element: {
    createElement: typeof createElement;
    Fragment: typeof ReactFragment;
    useEffect: typeof ReactEffect;
    useMemo: typeof ReactMemo;
    useState: typeof ReactState;
    useRef: typeof ReactRef;
    createRoot: (element: Element) => { render: (app: React.ReactNode) => void };
  };
  apiFetch: <T>(options: Options & { path: string }) => Promise<T>;
  i18n: { __: (message: string, domain: string) => string };
};

const runtime = (window as unknown as { wp: Runtime }).wp;
export const { createElement: h, Fragment, useEffect, useMemo, useRef, useState, createRoot } = runtime.element;
export const __ = (message: string, domain = 'tradematrix'): string => runtime.i18n.__(message, domain);
export { operationId, RequestError };

export function toRequestError(error: unknown): RequestError {
  return normalizeFailure(error, __('TradeMatrix could not confirm the request. Check the connection and try again.'));
}

export async function request<T>(path: string, options: Options = {}): Promise<T> {
  try {
    return await runtime.apiFetch<T>({ ...options, path: '/tradematrix/v1' + path });
  } catch (error) {
    throw toRequestError(error);
  }
}

export async function nativeRequest<T>(path: string, options: Pick<Options, 'signal'> = {}): Promise<T> {
  try {
    return await runtime.apiFetch<T>({ ...options, path });
  } catch (error) {
    throw toRequestError(error);
  }
}
