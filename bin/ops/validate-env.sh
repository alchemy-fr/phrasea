#!/bin/bash

# Validate a .env.local against the .env of the repository:
# - error: a variable unknown to .env (obsolete or misspelled);
# - error: a variable marked @change-me in .env that is not set, is empty,
#   still starts with __CHANGE_ME_ or keeps the .env default;
# - warning: any other variable whose value is the same as the .env default
#   (useless override, which also hides later changes of the default);
# - warning: a variable defined several times (the last definition wins).
# Values are compared as written, before any ${VAR} interpolation.
#
# With --interactive, each line that can be removed (unknown variable,
# definition overridden by a later one, value equal to the .env default) is
# shown with its reason and removed on confirmation; the file is backed up
# first, then validated again.
#
# Usage: bin/ops/validate-env.sh [-i|--interactive] [path/to/.env.local]
# Exit status: 0 = valid (warnings allowed), 1 = errors, 2 = usage error.

set -euo pipefail

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
ENV_FILE="${ROOT_DIR}/.env"
INTERACTIVE=0
LOCAL_FILE=""

function usage {
  echo "Usage: $0 [-i|--interactive] [path/to/.env.local]"
}

while [ $# -gt 0 ]; do
  case "$1" in
    -i|--interactive) INTERACTIVE=1 ;;
    -h|--help) usage; exit 0 ;;
    -*) >&2 usage; exit 2 ;;
    *)
      if [ -n "${LOCAL_FILE}" ]; then
        >&2 usage; exit 2
      fi
      LOCAL_FILE="$1"
      ;;
  esac
  shift
done
LOCAL_FILE="${LOCAL_FILE:-${ROOT_DIR}/.env.local}"

if [ -t 1 ]; then
  RED=$'\e[31m'; YELLOW=$'\e[33m'; GREEN=$'\e[32m'; DIM=$'\e[2m'; RESET=$'\e[0m'
else
  RED=''; YELLOW=''; GREEN=''; DIM=''; RESET=''
fi

if [ ! -f "${ENV_FILE}" ]; then
  >&2 echo "${RED}.env not found at ${ENV_FILE}${RESET}"
  exit 2
fi
if [ ! -f "${LOCAL_FILE}" ]; then
  >&2 echo "${RED}${LOCAL_FILE} not found: copy the @change-me variables of .env into it and set them.${RESET}"
  exit 1
fi
if [ "${INTERACTIVE}" = 1 ] && ! { : < /dev/tty; } 2>/dev/null; then
  >&2 echo "${RED}--interactive needs a terminal.${RESET}"
  exit 2
fi

ASSIGNMENT_RE='^[[:space:]]*(export[[:space:]]+)?([A-Za-z_][A-Za-z0-9_]*)=(.*)$'
SINGLE_QUOTED_RE="^'([^']*)'"
DOUBLE_QUOTED_RE='^"(([^"\\]|\\.)*)"'

# Value of an assignment as Compose reads it: content of the quotes, or the
# unquoted text without its inline " # comment" and surrounding spaces.
function parse_value {
  local raw="$1"
  if [[ "${raw}" =~ ${SINGLE_QUOTED_RE} ]]; then
    printf '%s' "${BASH_REMATCH[1]}"
  elif [[ "${raw}" =~ ${DOUBLE_QUOTED_RE} ]]; then
    printf '%s' "${BASH_REMATCH[1]}"
  else
    raw="${raw%%[[:space:]]#*}"
    raw="${raw#"${raw%%[![:space:]]*}"}"
    raw="${raw%"${raw##*[![:space:]]}"}"
    printf '%s' "${raw}"
  fi
}

# Read a dotenv file into the global arrays:
# - E_KEY, E_VALUE, E_START, E_END: one entry per assignment (a quoted value
#   may span several lines, from E_START to E_END, 1-based);
# - E_CHANGE_ME: 1 when the assignment follows a "# @change-me" line;
# - INVALID_LINES: the lines that are neither blank, comments nor assignments.
function scan_file {
  local file="$1" count i raw change_me_pending=0 start key
  E_KEY=(); E_VALUE=(); E_START=(); E_END=(); E_CHANGE_ME=(); INVALID_LINES=()
  mapfile -t FILE_LINES < "$file"
  count=${#FILE_LINES[@]}
  i=0
  while [ "$i" -lt "$count" ]; do
    local line="${FILE_LINES[$i]}"
    start=$((i + 1))
    if [[ "${line}" =~ ^[[:space:]]*#[[:space:]]*@change-me[[:space:]]*$ ]]; then
      change_me_pending=1
    elif [[ "${line}" =~ ${ASSIGNMENT_RE} ]]; then
      key="${BASH_REMATCH[2]}"
      raw="${BASH_REMATCH[3]}"
      if [[ "${raw}" == \"* ]]; then
        while ! [[ "${raw}" =~ ${DOUBLE_QUOTED_RE} ]] && [ $((i + 1)) -lt "$count" ]; do
          i=$((i + 1)); raw+=$'\n'"${FILE_LINES[$i]}"
        done
      elif [[ "${raw}" == \'* ]]; then
        while ! [[ "${raw}" =~ ${SINGLE_QUOTED_RE} ]] && [ $((i + 1)) -lt "$count" ]; do
          i=$((i + 1)); raw+=$'\n'"${FILE_LINES[$i]}"
        done
      fi
      E_KEY+=("${key}")
      E_VALUE+=("$(parse_value "${raw}")")
      E_START+=("${start}")
      E_END+=($((i + 1)))
      E_CHANGE_ME+=("${change_me_pending}")
      change_me_pending=0
    elif ! [[ "${line}" =~ ^[[:space:]]*(#|$) ]]; then
      INVALID_LINES+=("${start}")
    fi
    i=$((i + 1))
  done
}

declare -A DEFAULTS=() CHANGE_ME=()
scan_file "${ENV_FILE}"
for i in "${!E_KEY[@]}"; do
  DEFAULTS["${E_KEY[$i]}"]="${E_VALUE[$i]}"
  if [ "${E_CHANGE_ME[$i]}" = 1 ]; then
    CHANGE_ME["${E_KEY[$i]}"]=1
  fi
done

# Analyse the .env.local: fills errors, warnings and, per removable entry
# index, REMOVABLE[index]=reason.
function analyse_local {
  local i key last
  declare -gA LAST=()
  declare -ga REMOVABLE=()
  errors=()
  warnings=()

  scan_file "${LOCAL_FILE}"

  for i in "${!E_KEY[@]}"; do
    LAST["${E_KEY[$i]}"]="$i"
  done

  for i in ${INVALID_LINES[@]+"${INVALID_LINES[@]}"}; do
    errors+=("line ${i}: not a KEY=value assignment")
  done

  for i in "${!E_KEY[@]}"; do
    key="${E_KEY[$i]}"
    last="${LAST[${key}]}"
    if [ -z "${DEFAULTS[${key}]+x}" ]; then
      errors+=("${key} (line ${E_START[$i]}): unknown to .env, obsolete or misspelled")
      REMOVABLE[$i]="${key} is unknown to .env (obsolete or misspelled)"
    elif [ "$i" != "${last}" ]; then
      warnings+=("${key} (line ${E_START[$i]}): overridden by line ${E_START[$last]}, the last definition wins")
      REMOVABLE[$i]="${key} is defined again at line ${E_START[$last]}, which wins"
    elif [ -z "${CHANGE_ME[${key}]+x}" ] && [ "${E_VALUE[$i]}" = "${DEFAULTS[${key}]}" ]; then
      warnings+=("${key} (line ${E_START[$i]}): same value as the .env default, the line can be removed")
      REMOVABLE[$i]="${key} has the same value as the .env default"
    fi
  done

  for key in "${!CHANGE_ME[@]}"; do
    if [ -z "${LAST[${key}]+x}" ]; then
      errors+=("${key}: @change-me, not defined")
      continue
    fi
    i="${LAST[${key}]}"
    if [ -z "${E_VALUE[$i]}" ]; then
      errors+=("${key} (line ${E_START[$i]}): @change-me, empty")
    elif [[ "${E_VALUE[$i]}" == __CHANGE_ME_* ]]; then
      errors+=("${key} (line ${E_START[$i]}): @change-me, still a __CHANGE_ME_ placeholder")
    elif [ "${E_VALUE[$i]}" = "${DEFAULTS[${key}]}" ]; then
      errors+=("${key} (line ${E_START[$i]}): @change-me, same value as the .env default")
    fi
  done
}

function print_sorted {
  local color="$1" label="$2"; shift 2
  [ $# -eq 0 ] && return 0
  echo "${color}${label} ($#):${RESET}"
  printf '%s\n' "$@" | LC_ALL=C sort -V | sed 's/^/  - /'
}

function report {
  echo "Validating ${LOCAL_FILE} against ${ENV_FILE}"
  print_sorted "${RED}" "Errors" ${errors[@]+"${errors[@]}"}
  print_sorted "${YELLOW}" "Warnings" ${warnings[@]+"${warnings[@]}"}
  if [ ${#errors[@]} -gt 0 ]; then
    return 1
  fi
  echo "${GREEN}OK${RESET}"
}

function backup_path {
  local stamp
  stamp="$(date +%Y%m%d-%H%M%S)"
  # Keep the "*.local" suffix, ignored by git like the .env.local itself.
  if [[ "${LOCAL_FILE}" == *.local ]]; then
    printf '%s' "${LOCAL_FILE%.local}.backup-${stamp}.local"
  else
    printf '%s' "${LOCAL_FILE}.backup-${stamp}"
  fi
}

function interactive_cleanup {
  local i n answer remove_all=0 backup
  local -A remove_lines=() kept=()
  local -a selected=()

  if [ ${#REMOVABLE[@]} -eq 0 ]; then
    echo
    echo "Nothing to remove."
    return
  fi

  echo
  echo "${#REMOVABLE[@]} line(s) can be removed. Answer y (remove), n (keep, default), a (remove all the next ones), q (stop)."
  for i in "${!REMOVABLE[@]}"; do
    echo
    if [ -n "${kept[${E_KEY[$i]}]+x}" ]; then
      # Removing the last definition would make the kept earlier one win.
      echo "${DIM}Line ${E_START[$i]} kept: ${E_KEY[$i]} is still defined at line ${kept[${E_KEY[$i]}]}.${RESET}"
      continue
    fi
    echo "${YELLOW}${REMOVABLE[$i]}${RESET}"
    for ((n = E_START[i]; n <= E_END[i]; n++)); do
      printf '%s%5d |%s %s\n' "${DIM}" "$n" "${RESET}" "${FILE_LINES[$((n - 1))]}"
    done
    if [ "${remove_all}" = 1 ]; then
      answer=y
      echo "Remove? [y/N/a/q] a"
    else
      read -r -p "Remove? [y/N/a/q] " answer < /dev/tty || answer=q
    fi
    case "${answer}" in
      y|Y|yes) selected+=("$i") ;;
      a|A) remove_all=1; selected+=("$i") ;;
      q|Q) break ;;
      *) kept["${E_KEY[$i]}"]="${E_START[$i]}" ;;
    esac
  done

  echo
  if [ ${#selected[@]} -eq 0 ]; then
    echo "No line removed."
    return 0
  fi

  for i in "${selected[@]}"; do
    for ((n = E_START[i]; n <= E_END[i]; n++)); do
      remove_lines[$n]=1
    done
  done

  backup="$(backup_path)"
  cp -p "${LOCAL_FILE}" "${backup}"
  for n in "${!FILE_LINES[@]}"; do
    if [ -z "${remove_lines[$((n + 1))]+x}" ]; then
      printf '%s\n' "${FILE_LINES[$n]}"
    fi
  done > "${LOCAL_FILE}"

  echo "${GREEN}${#selected[@]} definition(s) removed (${#remove_lines[@]} line(s)), backup in ${backup}${RESET}"
  echo
  analyse_local
  report
}

analyse_local
if [ "${INTERACTIVE}" = 0 ]; then
  report
  exit
fi

report || true
interactive_cleanup || exit
[ ${#errors[@]} -eq 0 ]
