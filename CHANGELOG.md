# @prc/block-forms

## 1.5.0

### Minor Changes

- a4ab82f: Forms now report how far readers get. The form editor has an Analytics panel with views, starts, submissions, and completion rate, and a funnel view that shows each page and the fields where readers leave or get stuck. All Forms has a sortable Completion (30d) column. The plugin stores daily counters only, with no personal data, and keeps them for 13 months.

### Patch Changes

- c4ed0fa: Admin lists, data forms, and settings screens now run on DataViews 22.1, the version that ships with Gutenberg 24.5. Row and bulk actions in admin lists show text labels such as "Edit" and "Move to trash" instead of icons.
- 035be63: The Forms, Quizzes, and Datasets DataViews lists now declare their fields once in PHP through the shell's Entity Fields bridge. Labels, filter options, and sort settings come from PHP. Renders and value getters come from each plugin's field module. The duplicated filter options in the list boot data are gone.
- Updated dependencies [c4ed0fa]
    - @prc/components@1.3.5

## 1.2.3

### Patch Changes

- 1d96db5: These plugins now require the renamed PRC Shared plugin, `prc-shared`, instead of `prc-scripts`.
