"""Guard Dockerfile Python package pins against unpinned musllinux sdist fallbacks."""
import json
from pathlib import Path
import re
import unittest


ROOT = Path(__file__).resolve().parents[2]


def extract_pip_install_specs(dockerfile_text):
    """Return pinned/unpinned package specs from Dockerfile's pip install command."""
    match = re.search(
        r'python3\s+-m\s+pip\s+install\b(?P<body>.*?)(?:\n\s*&&\s|\n\s*\n|\Z)',
        dockerfile_text,
        re.DOTALL,
    )
    if not match:
        raise AssertionError('Dockerfile pip install block not found')

    body = match.group('body').replace('\\\n', ' ')
    specs = []
    for token in re.findall(r"'([^']+)'", body):
        if '==' in token or '>=' in token or '<=' in token or re.match(r'^[A-Za-z0-9_.-]+$', token):
            specs.append(token)
    return specs


class DockerPythonPinsTest(unittest.TestCase):
    def test_dockerfile_pins_lxml_to_match_portable_python_manifest(self):
        dockerfile = (ROOT / 'Dockerfile').read_text(encoding='utf-8')
        manifest = json.loads((ROOT / 'licenses' / 'portable-python.json').read_text(encoding='utf-8'))

        specs = extract_pip_install_specs(dockerfile)
        self.assertGreater(len(specs), 0)

        for spec in specs:
            self.assertRegex(
                spec,
                r'^[A-Za-z0-9_.-]+==[A-Za-z0-9.+_-]+$',
                f'Dockerfile pip package must use an exact == version pin: {spec}',
            )

        portable_lxml = next(
            (pkg for pkg in manifest['packages'] if pkg.startswith('lxml==')),
            None,
        )
        self.assertIsNotNone(portable_lxml, 'licenses/portable-python.json must pin lxml==...')
        self.assertIn(
            portable_lxml,
            specs,
            f'Dockerfile must pin {portable_lxml} to avoid unpinned source builds on Alpine',
        )


if __name__ == '__main__':
    unittest.main()
