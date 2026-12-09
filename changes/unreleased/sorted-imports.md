---
section: Tooling
kind: changed
---
The php-cs-fixer ruleset adds `ordered_imports` and `no_extra_blank_lines`: imports in alphabetical order and no runs of blank lines, which PSR-12 left to taste and the tree had drifted on (78 files fixed, no code changed). The skeleton takes the same two rules, so an app started from it is held to them too.
