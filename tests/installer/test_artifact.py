import importlib.util
import io
import pathlib
import tarfile
import tempfile
import unittest

spec = importlib.util.spec_from_file_location('artifact', pathlib.Path(__file__).parents[2] / 'scripts/artifact.py')
a = importlib.util.module_from_spec(spec)
spec.loader.exec_module(a)

class ArtifactTests(unittest.TestCase):
    def archive(self, root, names):
        path = root / 'bundle.tar'
        with tarfile.open(path, 'w') as archive:
            for name, kind in names:
                item = tarfile.TarInfo(name)
                item.type = kind
                item.size = 0
                archive.addfile(item, io.BytesIO())
        return path

    def test_bad_paths_duplicates_links(self):
        for names in [[('../src/x', tarfile.REGTYPE)], [('other/x', tarfile.REGTYPE)], [('src/x', tarfile.SYMTYPE)], [('src/x', tarfile.REGTYPE)] * 2, [('src/.env', tarfile.REGTYPE)]]:
            with self.subTest(names=names), tempfile.TemporaryDirectory() as tmp:
                root = pathlib.Path(tmp)
                with self.assertRaises(ValueError):
                    a.unpack(self.archive(root, names), root/'out')
                self.assertFalse((root/'out').exists())

    def test_hidden_vendor_files(self):
        with tempfile.TemporaryDirectory() as tmp:
            root = pathlib.Path(tmp)
            a.unpack(self.archive(root, [('vendor/psr/container/.gitignore', tarfile.REGTYPE)]), root/'out')
            self.assertTrue((root/'out/vendor/psr/container/.gitignore').is_file())

    def test_conflicts_and_security_diagnostics(self):
        cases = [
            [('src/x', tarfile.REGTYPE), ('src/x/y', tarfile.REGTYPE)],
            [('src/x/y', tarfile.REGTYPE), ('src/x', tarfile.REGTYPE)],
            [('/src/x', tarfile.REGTYPE)], [('src/x', tarfile.LNKTYPE)],
            [('src/x', tarfile.FIFOTYPE)], [('vendor/.git/config', tarfile.REGTYPE)],
            [('vendor/.env.local', tarfile.REGTYPE)], [('src/../x', tarfile.REGTYPE)],
            [('src/bad\nname', tarfile.SYMTYPE)],
        ]
        for names in cases:
            with self.subTest(names=names), tempfile.TemporaryDirectory() as tmp:
                root = pathlib.Path(tmp)
                with self.assertRaises(ValueError) as error:
                    a.unpack(self.archive(root, names), root/'out')
                self.assertIn('Archive member', str(error.exception))
                self.assertNotIn('\n', str(error.exception))
                self.assertFalse((root/'out').exists())

    def test_manifest_changes(self):
        with tempfile.TemporaryDirectory() as tmp:
            root = pathlib.Path(tmp)
            a.unpack(self.archive(root, [('src/x', tarfile.REGTYPE)]), root/'out')
            before = a.manifest(root/'out')
            (root/'out/src/x').write_text('changed')
            self.assertNotEqual(before, a.manifest(root/'out'))

    def test_nested_manifest_is_hashed(self):
        with tempfile.TemporaryDirectory() as tmp:
            root = pathlib.Path(tmp)
            (root/'src').mkdir()
            (root/'MANIFEST.json').write_text('{}')
            (root/'src/MANIFEST.json').write_text('content')
            self.assertEqual({'src/MANIFEST.json'}, set(a.manifest(root)))

    def test_required_files_missing(self):
        with tempfile.TemporaryDirectory() as tmp:
            with self.assertRaises(ValueError):
                a.required(pathlib.Path(tmp))

    def test_size_limit(self):
        with tempfile.TemporaryDirectory() as tmp:
            root = pathlib.Path(tmp)
            archive = self.archive(root, [('src/x', tarfile.REGTYPE)])
            previous = a.LIMIT
            try:
                a.LIMIT = 1
                with self.assertRaises(ValueError):
                    a.unpack(archive, root/'out')
            finally:
                a.LIMIT = previous

if __name__ == '__main__':
    unittest.main()
