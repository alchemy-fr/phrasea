#!/bin/bash

# Validate a .env.local against the .env of the repository:
# - error: a variable unknown to .env (obsolete or misspelled);
# - error: a variable marked @change-me in .env that is not set, is empty,
#   still starts with __CHANGE_ME_ or keeps the .env default;
# - error: a variable shorter than the "@min-length <n>" of its .env annotation
#   (counted in bytes);
# - warning: any other variable whose value is the same as the .env default
#   (useless override, which also hides later changes of the default);
# - warning: a variable defined several times (the last definition wins).
# Values are compared as written, before any ${VAR} interpolation.
#
# --interactive shows each line that can be removed (unknown variable,
# definition overridden by a later one, value equal to the .env default) with
# its reason and removes it on confirmation, then offers to set the @change-me
# variables in error: generated when .env gives them a "@generate <mode>"
# annotation (see the header of .env), typed in otherwise.
# --yes removes every removable line without asking; with --interactive, only
# the @change-me variables are then asked for.
# Each value is written to the file as soon as it is set; the file is backed up
# before its first change, and validated again at the end.
#
# Usage: bin/ops/validate-env.sh [-i|--interactive] [-y|--yes] [path/to/.env.local]
# Exit status: 0 = valid (warnings allowed), 1 = errors, 2 = usage error.

set -euo pipefail

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
ENV_FILE="${ROOT_DIR}/.env"
INTERACTIVE=0
YES=0
LOCAL_FILE=""

function usage {
  echo "Usage: $0 [-i|--interactive] [-y|--yes] [path/to/.env.local]"
}

while [ $# -gt 0 ]; do
  case "$1" in
    -i|--interactive) INTERACTIVE=1 ;;
    -y|--yes) YES=1 ;;
    -iy|-yi) INTERACTIVE=1; YES=1 ;;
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
  RED=$'\e[31m'; YELLOW=$'\e[33m'; GREEN=$'\e[32m'; BOLD=$'\e[1m'; DIM=$'\e[2m'; RESET=$'\e[0m'
else
  RED=''; YELLOW=''; GREEN=''; BOLD=''; DIM=''; RESET=''
fi

if [ ! -f "${ENV_FILE}" ]; then
  >&2 echo "${RED}.env not found at ${ENV_FILE}${RESET}"
  exit 2
fi
if [ "${INTERACTIVE}" = 1 ] && ! { : < /dev/tty; } 2>/dev/null; then
  >&2 echo "${RED}--interactive needs a terminal.${RESET}"
  exit 2
fi
if [ ! -f "${LOCAL_FILE}" ]; then
  if [ "${INTERACTIVE}" = 1 ]; then
    : > "${LOCAL_FILE}"
    echo "Created an empty ${LOCAL_FILE}"
  else
    >&2 echo "${RED}${LOCAL_FILE} not found: create it with --interactive, or copy the @change-me variables of .env into it and set them.${RESET}"
    exit 1
  fi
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
# - E_KEY, E_PREFIX ("export " or ""), E_VALUE, E_START, E_END: one entry per
#   assignment (a quoted value may span several lines, from E_START to E_END,
#   1-based);
# - E_CHANGE_ME (1 after a "# @change-me" line), E_GENERATE (the mode of a
#   "# @generate <mode>" line), E_MIN_LENGTH (the value of a "# @min-length <n>"
#   line), E_DOC (the other comment lines right above);
# - INVALID_LINES: the lines that are neither blank, comments nor assignments.
function scan_file {
  local file="$1" count i raw start key
  local change_me_pending=0 generate_pending="" min_length_pending="" doc_pending=""
  E_KEY=(); E_PREFIX=(); E_VALUE=(); E_START=(); E_END=()
  E_CHANGE_ME=(); E_GENERATE=(); E_MIN_LENGTH=(); E_DOC=(); INVALID_LINES=()
  mapfile -t FILE_LINES < "$file"
  count=${#FILE_LINES[@]}
  i=0
  while [ "$i" -lt "$count" ]; do
    local line="${FILE_LINES[$i]}"
    start=$((i + 1))
    if [[ "${line}" =~ ^[[:space:]]*#[[:space:]]*@change-me[[:space:]]*$ ]]; then
      change_me_pending=1
    elif [[ "${line}" =~ ^[[:space:]]*#[[:space:]]*@generate[[:space:]]+(.*[^[:space:]])[[:space:]]*$ ]]; then
      generate_pending="${BASH_REMATCH[1]}"
    elif [[ "${line}" =~ ^[[:space:]]*#[[:space:]]*@min-length[[:space:]]+(.*[^[:space:]])[[:space:]]*$ ]]; then
      min_length_pending="${BASH_REMATCH[1]}"
    elif [[ "${line}" =~ ^[[:space:]]*#[[:space:]]*@ ]]; then
      :
    elif [[ "${line}" =~ ^[[:space:]]*#[[:space:]]?(.*)$ ]]; then
      doc_pending+="${BASH_REMATCH[1]}"$'\n'
    elif [[ "${line}" =~ ^[[:space:]]*$ ]]; then
      doc_pending=""
    elif [[ "${line}" =~ ${ASSIGNMENT_RE} ]]; then
      E_PREFIX+=("${BASH_REMATCH[1]:+export }")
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
      E_GENERATE+=("${generate_pending}")
      E_MIN_LENGTH+=("${min_length_pending}")
      E_DOC+=("${doc_pending}")
      change_me_pending=0; generate_pending=""; min_length_pending=""; doc_pending=""
    else
      INVALID_LINES+=("${start}")
    fi
    i=$((i + 1))
  done
}

declare -A DEFAULTS=() CHANGE_ME=() GENERATOR=() MIN_LENGTH=() DOC=()
CHANGE_ME_KEYS=()
scan_file "${ENV_FILE}"
for i in "${!E_KEY[@]}"; do
  key="${E_KEY[$i]}"
  DEFAULTS["${key}"]="${E_VALUE[$i]}"
  DOC["${key}"]="${E_DOC[$i]}"
  if [ "${E_CHANGE_ME[$i]}" = 1 ] && [ -z "${CHANGE_ME[${key}]+x}" ]; then
    CHANGE_ME["${key}"]=1
    CHANGE_ME_KEYS+=("${key}")
  fi
  if [ -n "${E_GENERATE[$i]}" ]; then
    GENERATOR["${key}"]="${E_GENERATE[$i]}"
  fi
  if [ -n "${E_MIN_LENGTH[$i]}" ]; then
    if ! [[ "${E_MIN_LENGTH[$i]}" =~ ^[1-9][0-9]*$ ]]; then
      >&2 echo "${RED}Invalid @min-length of ${key} in ${ENV_FILE}: ${E_MIN_LENGTH[$i]}${RESET}"
      exit 2
    fi
    MIN_LENGTH["${key}"]="${E_MIN_LENGTH[$i]}"
  fi
done

# Length in bytes, which is what a signing key is measured in.
function byte_length {
  local LC_ALL=C
  printf '%s' "${#1}"
}

# Analyse the .env.local into errors, warnings, REMOVABLE (entry index =>
# reason), INVALID_CHANGE_ME (key => reason) and LAST (key => index of its
# last entry).
function analyse_local {
  local i key last length
  declare -gA LAST=() INVALID_CHANGE_ME=()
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

  for key in "${CHANGE_ME_KEYS[@]}"; do
    if [ -z "${LAST[${key}]+x}" ]; then
      INVALID_CHANGE_ME["${key}"]="not defined"
      errors+=("${key}: @change-me, not defined")
      continue
    fi
    i="${LAST[${key}]}"
    if [ -z "${E_VALUE[$i]}" ]; then
      INVALID_CHANGE_ME["${key}"]="empty"
    elif [[ "${E_VALUE[$i]}" == __CHANGE_ME_* ]]; then
      INVALID_CHANGE_ME["${key}"]="still a __CHANGE_ME_ placeholder"
    elif [ "${E_VALUE[$i]}" = "${DEFAULTS[${key}]}" ]; then
      INVALID_CHANGE_ME["${key}"]="same value as the .env default"
    else
      continue
    fi
    errors+=("${key} (line ${E_START[$i]}): @change-me, ${INVALID_CHANGE_ME[${key}]}")
  done

  for key in "${!MIN_LENGTH[@]}"; do
    [ -n "${LAST[${key}]+x}" ] || continue
    [ -z "${INVALID_CHANGE_ME[${key}]+x}" ] || continue
    i="${LAST[${key}]}"
    [ -n "${E_VALUE[$i]}" ] || continue
    length="$(byte_length "${E_VALUE[$i]}")"
    [ "${length}" -lt "${MIN_LENGTH[${key}]}" ] || continue
    errors+=("${key} (line ${E_START[$i]}): ${length} characters, at least ${MIN_LENGTH[${key}]} required (@min-length)")
    if [ -n "${CHANGE_ME[${key}]+x}" ]; then
      INVALID_CHANGE_ME["${key}"]="shorter than ${MIN_LENGTH[${key}]} characters"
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

function print_doc {
  [ -n "$1" ] || return 0
  printf '%s' "$1" | sed "s/^/  ${DIM}# /; s/\$/${RESET}/"
}

function ask {
  local answer
  read -r -p "$1" answer < /dev/tty || answer=q
  printf '%s' "${answer}"
}

BACKUP=""
CHANGED=0

# Rewrite the .env.local from the FILE_LINES of its last scan:
# - REMOVE_LINES: line number => 1, the lines to drop;
# - REPLACE_ENTRY: first line of an entry => its new text (the other lines of
#   the entry must be in REMOVE_LINES);
# - APPEND_LINES: lines added at the end.
function write_local {
  local n stamp
  if [ -z "${BACKUP}" ]; then
    stamp="$(date +%Y%m%d-%H%M%S)"
    # Keep the "*.local" suffix, ignored by git like the .env.local itself.
    if [[ "${LOCAL_FILE}" == *.local ]]; then
      BACKUP="${LOCAL_FILE%.local}.backup-${stamp}.local"
    else
      BACKUP="${LOCAL_FILE}.backup-${stamp}"
    fi
    cp -p "${LOCAL_FILE}" "${BACKUP}"
    echo "Backup of ${LOCAL_FILE} in ${BACKUP}"
  fi
  {
    for n in "${!FILE_LINES[@]}"; do
      if [ -n "${REPLACE_ENTRY[$((n + 1))]+x}" ]; then
        printf '%s\n' "${REPLACE_ENTRY[$((n + 1))]}"
      elif [ -z "${REMOVE_LINES[$((n + 1))]+x}" ]; then
        printf '%s\n' "${FILE_LINES[$n]}"
      fi
    done
    for n in ${APPEND_LINES[@]+"${APPEND_LINES[@]}"}; do
      printf '%s\n' "$n"
    done
  } > "${LOCAL_FILE}.tmp-$$"
  # Rewritten in place, to keep the owner and the permissions of the file.
  cat "${LOCAL_FILE}.tmp-$$" > "${LOCAL_FILE}"
  rm -f "${LOCAL_FILE}.tmp-$$"
  CHANGED=1
  REMOVE_LINES=(); REPLACE_ENTRY=(); APPEND_LINES=()
  analyse_local
}

function cleanup_lines {
  local i n answer remove_all="${YES}" removed=0
  local -A kept=()
  declare -gA REMOVE_LINES=() REPLACE_ENTRY=()
  declare -ga APPEND_LINES=()

  echo
  if [ ${#REMOVABLE[@]} -eq 0 ]; then
    echo "No line to remove."
    return
  fi

  echo "${BOLD}${#REMOVABLE[@]} line(s) can be removed.${RESET}"
  if [ "${remove_all}" = 0 ]; then
    echo "Answer y (remove), n (keep, default), a (remove this one and all the next ones), q (stop)."
  fi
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
    else
      answer="$(ask "Remove? [y/N/a/q] ")"
    fi
    case "${answer}" in
      a|A) remove_all=1 ;&
      y|Y|yes)
        for ((n = E_START[i]; n <= E_END[i]; n++)); do
          REMOVE_LINES[$n]=1
        done
        removed=$((removed + 1))
        ;;
      q|Q) break ;;
      *) kept["${E_KEY[$i]}"]="${E_START[$i]}" ;;
    esac
  done

  echo
  if [ "${removed}" = 0 ]; then
    echo "No line removed."
    return
  fi
  write_local
  echo "${GREEN}${removed} definition(s) removed (${#REMOVE_LINES[@]} line(s)).${RESET}"
}

function random_string {
  local length="$1" characters="${2:-A-Za-z0-9}" value
  value="$(set +o pipefail; LC_ALL=C tr -dc "${characters}" < /dev/urandom | head -c "${length}")"
  if [ "${#value}" != "${length}" ]; then
    >&2 echo "${RED}Cannot generate ${length} characters out of \"${characters}\".${RESET}"
    return 1
  fi
  printf '%s' "${value}"
}

function invalid_generator {
  >&2 echo "  ${RED}Invalid @generate: $1${RESET}"
  return 1
}

# Run a "@generate <mode>" annotation: sets GEN_VALUE and, for a key pair,
# GEN_OTHER_KEY and GEN_OTHER_VALUE.
function generate {
  local mode args
  read -r mode args <<< "$1"
  GEN_VALUE=""; GEN_OTHER_KEY=""; GEN_OTHER_VALUE=""
  case "${mode}" in
    random)
      local length characters
      read -r length characters <<< "${args}"
      [[ "${length}" =~ ^[1-9][0-9]*$ ]] || invalid_generator "$1" || return
      GEN_VALUE="$(random_string "${length}" ${characters:+"${characters}"})" || return
      ;;
    htpasswd)
      local password
      [[ "${args}" =~ ^[^[:space:]:]+$ ]] || invalid_generator "$1" || return
      password="$(random_string 24)" || return
      if command -v htpasswd > /dev/null; then
        GEN_VALUE="$(htpasswd -nbB -C 10 "${args}" "${password}" | head -n1)"
      else
        GEN_VALUE="${args}:$(openssl passwd -apr1 "${password}")"
      fi
      echo "  ${BOLD}Password of ${args}: ${password}${RESET} (only its hash is stored: note it now)"
      ;;
    x25519)
      local half other der secret public
      read -r half other <<< "${args}"
      [[ "${half}" =~ ^(public|secret)$ ]] && [ -n "${other}" ] || invalid_generator "$1" || return
      # The raw keys are the last 32 bytes of the DER encodings.
      der="$(openssl genpkey -algorithm X25519 -outform DER | base64 | tr -d '\n')"
      secret="$(base64 -d <<< "${der}" | tail -c 32 | base64 | tr -d '\n')"
      public="$(base64 -d <<< "${der}" | openssl pkey -inform DER -pubout -outform DER | tail -c 32 | base64 | tr -d '\n')"
      GEN_OTHER_KEY="${other}"
      if [ "${half}" = public ]; then
        GEN_VALUE="${public}"; GEN_OTHER_VALUE="${secret}"
      else
        GEN_VALUE="${secret}"; GEN_OTHER_VALUE="${public}"
      fi
      ;;
    *)
      invalid_generator "$1"
      ;;
  esac
}

# The variable holding the other half of a "x25519" key pair, empty otherwise.
function pair_partner {
  local mode half other
  read -r mode half other <<< "$1"
  if [ "${mode}" = x25519 ]; then
    printf '%s' "${other}"
  fi
}

# A value written so that Compose reads it back unchanged.
function quote_value {
  local value="$1"
  if [[ "${value}" =~ ^[A-Za-z0-9_./:@+=,-]*$ ]]; then
    printf '%s' "${value}"
  elif [[ "${value}" != *"'"* ]]; then
    printf "'%s'" "${value}"
  else
    value="${value//\\/\\\\}"
    value="${value//\"/\\\"}"
    value="${value//\$/\$\$}"
    printf '"%s"' "${value}"
  fi
}

function set_value {
  local key="$1" value="$2" i n
  if [ -n "${LAST[${key}]+x}" ]; then
    i="${LAST[${key}]}"
    REPLACE_ENTRY[${E_START[$i]}]="${E_PREFIX[$i]}${key}=$(quote_value "${value}")"
    for ((n = E_START[i] + 1; n <= E_END[i]; n++)); do
      REMOVE_LINES[$n]=1
    done
  else
    APPEND_LINES+=("${key}=$(quote_value "${value}")")
  fi
}

function set_change_me {
  local key answer partner generate_all=0 count=0
  local -A handled=()
  declare -gA REMOVE_LINES=() REPLACE_ENTRY=()
  declare -ga APPEND_LINES=()

  echo
  if [ ${#INVALID_CHANGE_ME[@]} -eq 0 ]; then
    echo "Every @change-me variable is set."
    return
  fi

  echo "${BOLD}${#INVALID_CHANGE_ME[@]} @change-me variable(s) to set.${RESET}"
  echo "${YELLOW}Only generate the values that nothing uses yet: a database, RabbitMQ, MinIO, Elasticsearch or"
  echo "Keycloak already initialised keeps its credentials and a new value breaks the access to it; a new"
  echo "secret key pair makes the secrets already encrypted with the old one unreadable.${RESET}"
  echo "With a generator: answer y (generate), n (skip, default), a (generate this one and all the next ones), q (stop)."
  echo "Without: type the value, or Enter to skip."

  for key in "${CHANGE_ME_KEYS[@]}"; do
    [ -n "${INVALID_CHANGE_ME[${key}]+x}" ] || continue
    [ -z "${handled[${key}]+x}" ] || continue
    echo
    echo "${YELLOW}${key}: ${INVALID_CHANGE_ME[${key}]}${RESET}"
    print_doc "${DOC[${key}]}"

    if [ -z "${GENERATOR[${key}]+x}" ]; then
      answer="$(ask "Value of ${key} (Enter to skip): ")"
      if [ -n "${answer}" ]; then
        set_value "${key}" "${answer}"
        write_local
        count=$((count + 1))
        echo "  Written to ${LOCAL_FILE}."
      fi
      continue
    fi

    # Both halves of a key pair come from a single generation, asked once.
    partner="$(pair_partner "${GENERATOR[${key}]}")"
    if [ -n "${partner}" ]; then
      handled["${partner}"]=1
      echo "  ${DIM}@generate ${GENERATOR[${key}]} (one pair for ${key} and ${partner})${RESET}"
    else
      echo "  ${DIM}@generate ${GENERATOR[${key}]}${RESET}"
    fi
    if [ "${generate_all}" = 1 ]; then
      answer=y
    else
      answer="$(ask "Generate? [y/N/a/q] ")"
    fi
    case "${answer}" in
      a|A) generate_all=1 ;&
      y|Y|yes)
        generate "${GENERATOR[${key}]}" || continue
        set_value "${key}" "${GEN_VALUE}"
        count=$((count + 1))
        if [ -n "${GEN_OTHER_KEY}" ]; then
          set_value "${GEN_OTHER_KEY}" "${GEN_OTHER_VALUE}"
          count=$((count + 1))
        fi
        write_local
        echo "  Generated${GEN_OTHER_KEY:+ along with ${GEN_OTHER_KEY}}, written to ${LOCAL_FILE}."
        ;;
      q|Q) break ;;
      *) ;;
    esac
  done

  echo
  if [ "${count}" = 0 ]; then
    echo "No variable set."
  else
    echo "${GREEN}${count} variable(s) set.${RESET}"
  fi
}

analyse_local
if [ "${INTERACTIVE}" = 0 ] && [ "${YES}" = 0 ]; then
  report
  exit
fi

report || true
cleanup_lines
if [ "${INTERACTIVE}" = 1 ]; then
  set_change_me
fi
if [ "${CHANGED}" = 1 ]; then
  echo
  report
  exit
fi
[ ${#errors[@]} -eq 0 ]
