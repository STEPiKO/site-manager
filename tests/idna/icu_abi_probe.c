/* Непривилегированный probe: layout берётся из установленных ICU headers. */
#include <stddef.h>
#include <stdint.h>
#include <stdio.h>
#include <unistd.h>
#include <unicode/uidna.h>
#include <unicode/uchar.h>
#include <unicode/uversion.h>

int main(void) {
    if (geteuid() == 0) { return 2; }
    UVersionInfo version, unicode;
    u_getVersion(version);
    u_getUnicodeVersion(unicode);
    printf("{\"header\":\"%s\",\"runtime\":[%u,%u,%u,%u],\"unicode\":[%u,%u,%u,%u],",
        U_ICU_VERSION, version[0], version[1], version[2], version[3],
        unicode[0], unicode[1], unicode[2], unicode[3]);
    printf("\"size\":%zu,\"alignment\":%zu,\"offsets\":[%zu,%zu,%zu,%zu,%zu,%zu],",
        sizeof(UIDNAInfo), _Alignof(UIDNAInfo), offsetof(UIDNAInfo,size),
        offsetof(UIDNAInfo,isTransitionalDifferent), offsetof(UIDNAInfo,reservedB3),
        offsetof(UIDNAInfo,errors), offsetof(UIDNAInfo,reservedI2), offsetof(UIDNAInfo,reservedI3));
    printf("\"widths\":[%zu,%zu,%zu,%zu],\"flags\":%u}\n",
        sizeof(UBool), sizeof(UErrorCode), sizeof(int32_t), sizeof(void *),
        UIDNA_USE_STD3_RULES | UIDNA_CHECK_BIDI | UIDNA_CHECK_CONTEXTJ |
        UIDNA_NONTRANSITIONAL_TO_ASCII | UIDNA_NONTRANSITIONAL_TO_UNICODE);
    return 0;
}
