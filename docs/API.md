# Interface

Base: `https://example.com/?rest_route=/bookshelf-sync/v1` followed by the path.
Requests and answers are JSON. Except for `/pair`, every request carries the
device's key in the header `X-Bookshelf-Key`. (`Authorization` isn't used because
many hosts remove it.)

## A book

| Field | |
| --- | --- |
| `id` | string, given by the site |
| `title` | string, required |
| `author` | string |
| `status` | `"to_read"` or `"read"` |
| `finished` | `"2026-12-31"`, `"2026"` or `""` (unknown) |
| `rating` | 1 to 5, or 0 for none |
| `isbn` | digits only (and `X`), or `""` |

## Requests

| | Body | Answer |
| --- | --- | --- |
| `POST /pair` | `{"code": "ABCD-EFGH", "name": "My e-reader"}` | `{"key": "…", "site": "…"}` |
| `GET /books` | | `{"books": […]}` |
| `POST /books` | a book without `id`, plus `client_id` | 201, `{"book": {…}}` |
| `POST /books/{id}` | only the fields to change | `{"book": {…}}` |
| `DELETE /books/{id}` | | `{"deleted": true}` |
| `DELETE /device` | | `{"deleted": true}`, the key stops working |

`client_id` is a random string made by the device. If the answer to `POST /books`
gets lost, the device repeats the request with the same `client_id`, and the site
returns the book it already added instead of a second one.

## Errors

| | |
| --- | --- |
| 400 | The values aren't valid. The device drops the change and shows `message`. |
| 401, 403 | Key unknown or revoked. For `/pair`: `"code": "bookshelf_sync_bad_code"`. |
| 404 | No such book. The device drops the change. |

After anything else the device keeps the change and tries again later.

The code for pairing works once, for ten minutes and for at most five tries.
