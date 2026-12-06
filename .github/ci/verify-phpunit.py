"""Allow SQLite skips only for tests required by the dedicated MySQL runners."""

import sys
from pathlib import Path
from xml.etree import ElementTree

MYSQL_TEST_FILES = {
    "tests/TestCase/Database/FoundationTest.php",
    "tests/TestCase/Database/MemberAuthenticationTest.php",
    "tests/TestCase/Database/PracticePhysicalDesignTest.php",
    "tests/TestCase/Poc03/TransferHttpTest.php",
    "tests/TestCase/Poc03/TransferTest.php",
    "tests/TestCase/Poc04/LearningTest.php",
    "tests/TestCase/Poc07/WithdrawalTest.php",
}


def main(report):
    skipped = ElementTree.parse(report).findall(".//testcase/skipped/..")
    unexpected = False
    for case in skipped:
        path = Path(case.get("file", ""))
        relative = path.relative_to(Path.cwd()) if path.is_absolute() else path
        if relative.as_posix() not in MYSQL_TEST_FILES:
            print(f"Unexpected PHPUnit skip: {relative}::{case.get('name')}", file=sys.stderr)
            unexpected = True
    return int(unexpected)


if __name__ == "__main__":
    sys.exit(main(sys.argv[1]))
