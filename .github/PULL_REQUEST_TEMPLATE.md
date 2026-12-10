## Related issue

<!-- The issue this was discussed in, e.g. "Closes #12". A pull request with no related issue is labelled needs-issue and may be closed. -->

## What and why

<!-- The behaviour change, and why. This becomes the release notes. -->

## AI assistance

<!--
Was an AI coding agent used? If so, which one, and what did you check yourself, beyond the gates?
Write "None" if no agent was used.
-->

## Upgrade note

<!-- Anything that breaks the PHP API, and what a consumer must change. Write "None" if nothing. -->

## Checklist

- [ ] The change was discussed and agreed in the related issue
- [ ] I searched open and closed pull requests and found none that already does this
- [ ] `composer before-stopping` passes locally (with `PAO_DISABLE=1` if you ran it from an AI agent)
- [ ] No serialized event name, stored class name, wire name, `ProcessType`, payload key, account code or id prefix was renamed
- [ ] Any new payload key decodes with a default when an older payload lacks it
- [ ] Names in code, tests and docs are fictional
- [ ] The affected guides, reference pages and examples are updated

<!--
CI is the proof that this change passes the gates: every gate runs on this pull request, and it is
merged only when every required check is green. You don't need to paste gate output here.
-->
