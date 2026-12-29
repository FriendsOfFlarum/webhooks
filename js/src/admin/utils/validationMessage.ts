import type RequestError from 'flarum/common/utils/RequestError';

/**
 * What the API says is wrong with the submitted values, or `null` for any other kind of error.
 */
export default function validationMessage(error: RequestError): string | null {
  if (error.status !== 422) return null;

  const details = (error.response?.errors ?? []).map(({ detail }) => detail).filter(Boolean);

  return details.join(' ') || null;
}
