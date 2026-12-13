import importlib.util
import json
import pathlib
import unittest
from unittest.mock import patch

module_path = pathlib.Path(__file__).resolve().parent / 'managed_order_client.py'
spec = importlib.util.spec_from_file_location('managed_order_client', module_path)
client = importlib.util.module_from_spec(spec)
spec.loader.exec_module(client)


class Response:
    def __enter__(self): return self
    def __exit__(self, *args): pass
    def read(self): return b'{"success":true,"httpStatus":200}'


class Opener:
    def open(self, request, timeout):
        self.request = request
        return Response()


class ManagedClientTest(unittest.TestCase):
    def test_rejects_insecure_or_missing_auth(self):
        with self.assertRaises(client.ManagedOrderError):
            client.request_managed_order('create', {'requestId': 'r1'}, endpoint='http://example.com', api_key='key', telegram_id='1')
        with self.assertRaises(client.ManagedOrderError):
            client.request_managed_order('create', {}, endpoint='https://example.com', api_key='key', telegram_id='1')

    def test_signed_request_contains_no_secret(self):
        opener = Opener()
        with patch.object(client.urllib.request, 'build_opener', return_value=opener):
            result = client.request_managed_order('status', {'requestId': 'r1'}, endpoint='https://example.com/orders', api_key='secret', telegram_id='1')
        self.assertTrue(result['success'])
        body = json.loads(opener.request.data)
        self.assertEqual(body['requestId'], 'r1')
        self.assertEqual(body['action'], 'status')
        self.assertNotIn('secret', opener.request.data.decode())
        self.assertTrue(opener.request.get_header('X-bridge-signature'))


if __name__ == '__main__':
    unittest.main()
