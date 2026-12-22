# Changelog

## 0.1.0-RC.12 - 2026-12-22

### Miscellaneous

- Add native return and param types to closures and arrow functions.

## 0.1.0-RC.10 - 2026-12-18

### Enhancements

- Operations with a streaming output member stream their responses with a 16 KiB cURL receive buffer set before the transfer starts, and `HttpRequestOptions::$responseBufferSize` defaults to 256 KiB.

## 0.1.0-RC.9 - 2026-12-12

### Bug fixes

- Turn off CURLOPT_PIPEWAIT for the automatic HTTP version policy, so concurrent requests no longer wait on one connection.
