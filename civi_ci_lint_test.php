<?php

/**
 * Throwaway file for testing civi-ci's civilint workflow. Do not merge.
 *
 * The spacing below is wrong on purpose: civilint should fail on it and the
 * "Suggest phpcbf fixes" job should post the fix as a review suggestion.
 */
function civi_ci_lint_test( $value ){
  return $value;
}
